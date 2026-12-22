<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\Audit;
use App\Catalogue\Catalogue;
use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Support\ApiResponse;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Many products at once.
 *
 * POST /products/import: rows from a spreadsheet (the web app reads the CSV
 * and sends them as JSON). With dry_run it only reports, row by row, what would
 * happen; without, it applies everything in one transaction, or nothing if any
 * row has a problem. Rows match existing products by SKU, then by barcode; a
 * blank cell leaves that field as it is. A "stock" value sets the count on hand.
 *
 * POST /products/bulk: change the price (by % or an amount, rounded), category
 * or for-sale status of chosen products.
 *
 * Tills receive every change on their next sync, as with single edits.
 */
class ProductBulkController extends Controller
{
    public const MAX_ROWS = 2000;

    public const MAX_BULK = 1000;

    private const MAX_MINOR = 999999999999;

    public function __construct(private readonly Catalogue $catalogue) {}

    private function tenantId(): string
    {
        return app(TenantContext::class)->id();
    }

    public function import(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'rows.*' => ['array'],
            'dry_run' => ['sometimes', 'boolean'],
            'branch_id' => ['nullable', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
        ]);
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $products = Product::query()->get()->keyBy(fn ($p) => mb_strtolower($p->sku));
        $byId = $products->keyBy('id');
        $barcodeOwner = DB::table('product_barcodes')->where('tenant_id', $tenantId)->pluck('product_id', 'barcode')->all();
        $categories = Category::query()->get()->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
        $branchId = $data['branch_id'] ?? null;
        $branches = DB::table('branches')->where('tenant_id', $tenantId)->pluck('id');
        if ($branchId === null && $branches->count() === 1) {
            $branchId = $branches->first();
        }

        // Names that belong to exactly one product, for rows with neither a SKU nor a known barcode.
        $byName = $products->groupBy(fn ($p) => mb_strtolower(trim($p->name)))->filter(fn ($g) => $g->count() === 1)->map->first();
        $onHand = $branchId === null ? [] : DB::table('stock_movements')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity_delta_milli) AS qty')->pluck('qty', 'product_id')->map(fn ($v) => (int) $v)->all();

        $results = [];
        $seenSku = [];
        $seenBarcode = [];
        $usedSkus = $products->keys()->flip()->all();
        foreach (array_values($data['rows']) as $i => $raw) {
            $results[] = $this->checkRow($i + 1, $raw, $products, $byId, $byName, $onHand, $barcodeOwner, $categories, $branchId, $seenSku, $seenBarcode, $usedSkus);
        }

        $summary = [
            'create' => count(array_filter($results, fn ($r) => $r['action'] === 'create')),
            'update' => count(array_filter($results, fn ($r) => $r['action'] === 'update')),
            'unchanged' => count(array_filter($results, fn ($r) => $r['action'] === 'unchanged')),
            'errors' => count(array_filter($results, fn ($r) => $r['action'] === 'error')),
            // One new category per name, however it is capitalised: the first spelling wins.
            'new_categories' => array_values(collect($results)->pluck('new_category')->filter()->unique(fn ($n) => mb_strtolower($n))->all()),
        ];
        $report = fn (bool $applied) => [
            'applied' => $applied,
            'summary' => $summary,
            'rows' => array_map(fn ($r) => array_intersect_key($r, array_flip(['row', 'action', 'sku', 'name', 'errors', 'changes'])), $results),
        ];

        if ($dryRun) {
            return ApiResponse::ok($report(false));
        }
        if ($summary['errors'] > 0) {
            return ApiResponse::error('validation_failed', "{$summary['errors']} row(s) need fixing before anything is imported.", 422);
        }

        $userId = $request->user()->id;
        DB::transaction(function () use ($results, $tenantId, $branchId, $userId, $summary, $categories) {
            $categoryIds = [];
            foreach ($summary['new_categories'] as $name) {
                $category = Category::create(['name' => $name, 'position' => 0, 'active' => true, 'version' => 1]);
                $this->catalogue->record('category', $category->id);
                $categoryIds[mb_strtolower($name)] = $category->id;
            }
            foreach ($categories as $key => $c) {
                $categoryIds[$key] ??= $c->id;
            }
            foreach ($results as $r) {
                if (! in_array($r['action'], ['create', 'update'], true)) {
                    continue;
                }
                $fields = $r['fields'];
                if (array_key_exists('category', $fields)) {
                    $fields['category_id'] = $fields['category'] === null ? null : $categoryIds[mb_strtolower($fields['category'])];
                    unset($fields['category']);
                }
                $barcodes = $fields['barcodes'] ?? null;
                $stock = $fields['stock_milli'] ?? null;
                unset($fields['barcodes'], $fields['stock_milli']);

                if ($r['action'] === 'create') {
                    $product = Product::create([
                        'unit' => 'each', 'tax_code' => ($fields['tax_rate_bp'] ?? 1500) > 0 ? 'VAT15' : 'ZERO', 'tax_rate_bp' => 1500,
                        'tax_inclusive' => true, 'active' => true, 'track_stock' => true, ...$fields, 'version' => 1,
                    ]);
                } else {
                    $product = Product::query()->findOrFail($r['product_id']);
                    $product->fill($fields);
                    $product->version++;
                    $product->save();
                }
                if ($barcodes !== null) {
                    $this->catalogue->setBarcodes($product, $barcodes);
                }
                $this->catalogue->record('product', $product->id);
                if ($stock !== null && $branchId !== null) {
                    $onHand = (int) DB::table('stock_movements')->where('tenant_id', $tenantId)->where('branch_id', $branchId)->where('product_id', $product->id)->sum('quantity_delta_milli');
                    if ($stock !== $onHand) {
                        DB::table('stock_movements')->insert([
                            'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'branch_id' => $branchId, 'product_id' => $product->id,
                            'quantity_delta_milli' => $stock - $onHand, 'reason' => 'count', 'note' => 'Spreadsheet import',
                            'recorded_by_user_id' => $userId, 'occurred_at' => now(),
                        ]);
                    }
                }
            }
            Audit::record('products.imported', null, ['created' => $summary['create'], 'updated' => $summary['update'], 'new_categories' => $summary['new_categories']]);
        });

        return ApiResponse::ok($report(true));
    }

    /**
     * What one spreadsheet row would do. Recognised keys (all optional except as noted):
     * sku, name, price_minor, cost_minor, barcodes (list), category, unit, tax_rate_bp,
     * tax_code, tax_inclusive, track_stock, active, reorder_level_milli, stock_milli.
     *
     * @return array<string, mixed>
     */
    private function checkRow(int $n, array $raw, $products, $byId, $byName, array $onHand, array $barcodeOwner, $categories, ?string $branchId, array &$seenSku, array &$seenBarcode, array &$usedSkus): array
    {
        $errors = [];
        $str = fn (string $k) => isset($raw[$k]) && is_scalar($raw[$k]) && trim((string) $raw[$k]) !== '' ? trim((string) $raw[$k]) : null;
        $int = function (string $k, int $min, int $max, string $label) use ($raw, &$errors): ?int {
            if (! array_key_exists($k, $raw) || $raw[$k] === null || $raw[$k] === '') {
                return null;
            }
            if (! is_int($raw[$k]) || $raw[$k] < $min || $raw[$k] > $max) {
                $errors[] = "{$label} is not a valid amount.";

                return null;
            }

            return $raw[$k];
        };
        $bool = function (string $k, string $label) use ($raw, &$errors): ?bool {
            if (! array_key_exists($k, $raw) || $raw[$k] === null || $raw[$k] === '') {
                return null;
            }
            if (! is_bool($raw[$k])) {
                $errors[] = "{$label} must be yes or no.";

                return null;
            }

            return $raw[$k];
        };

        $sku = $str('sku');
        $name = $str('name');
        $barcodes = null;
        if (array_key_exists('barcodes', $raw) && $raw['barcodes'] !== null) {
            $barcodes = is_array($raw['barcodes']) ? array_values(array_unique(array_filter(array_map(fn ($b) => is_scalar($b) ? trim((string) $b) : '', $raw['barcodes'])))) : [];
            foreach ($barcodes as $b) {
                if (! preg_match('/^[0-9A-Za-z\-\.]{1,64}$/', $b)) {
                    $errors[] = "Barcode \"{$b}\" can only have letters, digits, - and .";
                }
            }
            if (count($barcodes) > 20) {
                $errors[] = 'At most 20 barcodes per product.';
            }
            if ($barcodes === []) {
                $barcodes = null; // blank cell: leave as is
            }
        }

        // Which product is this? SKU first, then any of its barcodes, then (no SKU given) a name only one product has.
        $existing = $sku !== null ? ($products[mb_strtolower($sku)] ?? null) : null;
        if (! $existing && $barcodes) {
            foreach ($barcodes as $b) {
                if (isset($barcodeOwner[$b])) {
                    $existing = $byId[$barcodeOwner[$b]] ?? null;
                    break;
                }
            }
        }
        if (! $existing && $sku === null && $name !== null) {
            $existing = $byName[mb_strtolower($name)] ?? null;
        }

        $fields = [];
        if ($name !== null) {
            mb_strlen($name) > 200 ? $errors[] = 'Name is longer than 200 characters.' : $fields['name'] = $name;
        }
        $price = $int('price_minor', 0, self::MAX_MINOR, 'Price');
        if ($price !== null) {
            $fields['unit_price_minor'] = $price;
        }
        if (array_key_exists('cost_minor', $raw)) {
            $cost = $int('cost_minor', 0, self::MAX_MINOR, 'Cost');
            if ($cost !== null) {
                $fields['cost_minor'] = $cost;
            }
        }
        $reorder = $int('reorder_level_milli', 0, self::MAX_MINOR, 'Low-stock level');
        if ($reorder !== null) {
            $fields['reorder_level_milli'] = $reorder;
        }
        $rate = $int('tax_rate_bp', 0, 100000, 'Tax rate');
        if ($rate !== null) {
            $fields['tax_rate_bp'] = $rate;
            $fields['tax_code'] = $str('tax_code') ?? ($rate > 0 ? 'VAT15' : 'ZERO');
        } elseif (($code = $str('tax_code')) !== null) {
            $fields['tax_code'] = mb_substr($code, 0, 32);
        }
        if (($unit = $str('unit')) !== null) {
            $unit = mb_strtolower($unit);
            $unit = ['kilogram' => 'kg', 'kgs' => 'kg', 'litre' => 'l', 'liter' => 'l', 'ltr' => 'l', 'pc' => 'each', 'pcs' => 'each', 'unit' => 'each'][$unit] ?? $unit;
            in_array($unit, Product::UNITS, true) ? $fields['unit'] = $unit : $errors[] = 'Sold by must be each, kg or l.';
        }
        foreach (['tax_inclusive' => 'Tax included', 'track_stock' => 'Counted as stock', 'active' => 'For sale'] as $k => $label) {
            $v = $bool($k, $label);
            if ($v !== null) {
                $fields[$k] = $v;
            }
        }
        $newCategory = null;
        if (($category = $str('category')) !== null) {
            if (mb_strlen($category) > 60) {
                $errors[] = 'Category name is longer than 60 characters.';
            } else {
                $fields['category'] = $categories[mb_strtolower($category)]->name ?? $category;
                if (! isset($categories[mb_strtolower($category)])) {
                    $newCategory = $category;
                }
            }
        }
        $stock = $int('stock_milli', 0, self::MAX_MINOR, 'Stock');
        if ($stock !== null) {
            $branchId === null ? $errors[] = 'Choose which branch the stock is in.' : $fields['stock_milli'] = $stock;
        }
        if ($barcodes !== null) {
            foreach ($barcodes as $b) {
                $owner = $barcodeOwner[$b] ?? null;
                if ($owner !== null && $owner !== $existing?->id) {
                    $errors[] = "Barcode {$b} is already on ".($byId[$owner]->name ?? 'another product').'.';
                }
                if (isset($seenBarcode[$b])) {
                    $errors[] = "Barcode {$b} is also on row {$seenBarcode[$b]}.";
                }
                $seenBarcode[$b] = $n;
            }
            $fields['barcodes'] = $barcodes;
        }

        if ($existing) {
            $sku ??= $existing->sku;
            if (isset($seenSku[mb_strtolower($sku)])) {
                $errors[] = "This product is also on row {$seenSku[mb_strtolower($sku)]}.";
            }
            $seenSku[mb_strtolower($sku)] = $n;
            // Only real changes count; an export imported straight back changes nothing.
            $current = [...$existing->only(['name', 'unit_price_minor', 'cost_minor', 'reorder_level_milli', 'tax_rate_bp', 'tax_code', 'unit', 'tax_inclusive', 'track_stock', 'active']),
                'category' => $existing->category_id ? ($categories->firstWhere('id', $existing->category_id)?->name) : null,
                'barcodes' => $this->catalogue->barcodes($existing->id)];
            $changes = [];
            foreach ($fields as $k => $v) {
                if ($k === 'stock_milli') {
                    if ($v === ($onHand[$existing->id] ?? 0)) {
                        unset($fields[$k]);
                    } else {
                        $changes[] = 'stock';
                    }

                    continue;
                }
                $was = $current[$k] ?? null;
                $same = $k === 'barcodes' ? collect($v)->sort()->values()->all() === collect($was)->sort()->values()->all() : $was === $v;
                if (! $same) {
                    $changes[] = $k === 'unit_price_minor' ? 'price' : ($k === 'cost_minor' ? 'cost' : $k);
                } else {
                    unset($fields[$k]);
                }
            }

            return [
                'row' => $n, 'action' => $errors ? 'error' : ($fields === [] ? 'unchanged' : 'update'), 'sku' => $sku, 'name' => $name ?? $existing->name,
                'errors' => $errors, 'changes' => array_values(array_unique($changes)), 'product_id' => $existing->id, 'fields' => $fields, 'new_category' => $newCategory,
            ];
        }

        // A new product: it needs a name and a price; a SKU is made up from the name if missing.
        if ($name === null) {
            $errors[] = 'A new product needs a name.';
        }
        if ($price === null && ! in_array('Price is not a valid amount.', $errors, true)) {
            $errors[] = 'A new product needs a price.';
        }
        if ($sku === null && $name !== null) {
            $sku = $this->makeSku($name, $usedSkus);
        } elseif ($sku !== null) {
            if (mb_strlen($sku) > 64) {
                $errors[] = 'SKU is longer than 64 characters.';
            }
            if (isset($seenSku[mb_strtolower($sku)])) {
                $errors[] = "SKU {$sku} is also on row {$seenSku[mb_strtolower($sku)]}.";
            }
        }
        if ($sku !== null) {
            $seenSku[mb_strtolower($sku)] = $n;
            $usedSkus[mb_strtolower($sku)] = true;
            $fields['sku'] = $sku;
        }

        return [
            'row' => $n, 'action' => $errors ? 'error' : 'create', 'sku' => $sku, 'name' => $name, 'errors' => $errors,
            'changes' => [], 'product_id' => null, 'fields' => $fields, 'new_category' => $newCategory,
        ];
    }

    /** "White bread 700g" → WHITE-BREAD-700G, made unique with -2, -3… */
    private function makeSku(string $name, array $used): string
    {
        $base = mb_substr(trim((string) preg_replace('/[^A-Z0-9]+/', '-', strtoupper(Str::ascii($name))), '-'), 0, 40) ?: 'ITEM';
        $sku = $base;
        for ($i = 2; isset($used[mb_strtolower($sku)]); $i++) {
            $sku = "{$base}-{$i}";
        }

        return $sku;
    }

    public function bulk(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BULK],
            'product_ids.*' => ['uuid', 'distinct'],
            'action' => ['required', Rule::in(['price_percent', 'price_amount', 'set_category', 'set_active'])],
            'percent' => ['required_if:action,price_percent', 'numeric', 'between:-90,1000'],
            'amount_minor' => ['required_if:action,price_amount', 'integer', 'between:-'.self::MAX_MINOR.','.self::MAX_MINOR],
            // Round new prices up to a multiple of this many cents (5 → 0.05); 1 means no rounding.
            'round_to_minor' => ['nullable', 'integer', Rule::in([1, 5, 10, 50, 100])],
            'category_id' => ['nullable', 'uuid', Rule::exists('categories', 'id')->where('tenant_id', $tenantId)],
            'active' => ['required_if:action,set_active', 'boolean'],
        ]);
        $products = Product::query()->whereIn('id', $data['product_ids'])->get();
        if ($products->count() !== count($data['product_ids'])) {
            throw new ApiException('not_found', 'Some of those products do not exist.', 404);
        }
        $round = (int) ($data['round_to_minor'] ?? 1);
        $newPrice = function (int $price) use ($data, $round): int {
            $raw = $data['action'] === 'price_percent'
                ? (int) round($price * (1 + ((float) $data['percent']) / 100))
                : $price + (int) $data['amount_minor'];
            $rounded = $round > 1 ? (int) (ceil($raw / $round) * $round) : $raw;

            return max(0, min(self::MAX_MINOR, $rounded));
        };

        $changed = 0;
        DB::transaction(function () use ($products, $data, $newPrice, &$changed) {
            foreach ($products as $product) {
                $before = $product->only(['unit_price_minor', 'category_id', 'active']);
                match ($data['action']) {
                    'price_percent', 'price_amount' => $product->unit_price_minor = $newPrice((int) $product->unit_price_minor),
                    'set_category' => $product->category_id = $data['category_id'] ?? null,
                    'set_active' => $product->active = (bool) $data['active'],
                };
                if ($product->only(['unit_price_minor', 'category_id', 'active']) == $before) {
                    continue;
                }
                $product->version++;
                $product->save();
                $this->catalogue->record('product', $product->id);
                $changed++;
            }
            Audit::record('products.bulk_updated', null, [
                'action' => $data['action'], 'count' => $changed,
                ...array_intersect_key($data, array_flip(['percent', 'amount_minor', 'round_to_minor', 'category_id', 'active'])),
            ]);
        });

        return ApiResponse::ok(['updated' => $changed, 'products' => $products->map(fn ($p) => $this->catalogue->productForBackOffice($p))->values()]);
    }
}
