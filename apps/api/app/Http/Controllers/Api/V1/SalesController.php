<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Reports\Reports;
use App\Sales\PaymentStatus;
use App\Support\ApiResponse;
use App\Support\Cursor;
use App\Support\Like;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * GET /sales and GET /sales/{id}: every sale the tills synced, for finding a
 * receipt, seeing what was sold, how it was paid and what was refunded. Read only.
 */
class SalesController extends Controller
{
    public function __construct(private readonly Reports $reports) {}

    private function tenantId(): string
    {
        return app(TenantContext::class)->id();
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:40'],
            'branch_id' => ['nullable', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
            'register_id' => ['nullable', 'uuid'],
            'user_id' => ['nullable', 'uuid'],
            'customer_id' => ['nullable', 'uuid'],
            'method_code' => ['nullable', 'string', 'max:32'],
            'min_total_minor' => ['nullable', 'integer', 'min:0'],
            'max_total_minor' => ['nullable', 'integer', 'min:0'],
            'cursor' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.Cursor::MAX_LIMIT],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        if (! isset($data['from']) && $q === '') {
            throw new ApiException('validation_failed', 'Choose a period, or search for a receipt number.', 422);
        }
        $limit = (int) ($data['limit'] ?? 50);

        $query = DB::table('sales')->where('tenant_id', $tenantId);
        if (isset($data['from'])) {
            if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) >= Reports::MAX_DAYS) {
                throw new ApiException('validation_failed', 'Choose a period of at most '.Reports::MAX_DAYS.' days.', 422);
            }
            [$start, $end] = $this->reports->window($data['from'], $data['to']);
            $query->where('completed_at', '>=', $start)->where('completed_at', '<', $end);
        }
        if ($q !== '') {
            Like::contains($query, 'receipt_number', strtoupper($q));
        }
        foreach (['branch_id' => 'branch_id', 'register_id' => 'register_id', 'user_id' => 'actor_user_id', 'customer_id' => 'customer_id'] as $param => $column) {
            if (! empty($data[$param])) {
                $query->where($column, $data[$param]);
            }
        }
        if (isset($data['min_total_minor'])) {
            $query->where('total_minor', '>=', $data['min_total_minor']);
        }
        if (isset($data['max_total_minor'])) {
            $query->where('total_minor', '<=', $data['max_total_minor']);
        }
        if (! empty($data['method_code'])) {
            $query->whereExists(fn ($s) => $s->from('sale_payments')->whereColumn('sale_payments.sale_id', 'sales.id')
                ->where('sale_payments.tenant_id', $tenantId)->where('sale_payments.method_code', $data['method_code']));
        }

        $rows = Cursor::apply($query, $data['cursor'] ?? null, $limit, 'completed_at', 'id')
            ->get(['id', 'receipt_number', 'completed_at', 'branch_id', 'register_id', 'device_id', 'actor_user_id', 'customer_id', 'currency', 'total_minor', 'tax_minor', 'discount_minor', 'table_label', 'order_number']);
        [$page, $next] = Cursor::page($rows, $limit, 'completed_at', 'id');

        return ApiResponse::ok(['items' => $this->summaries(collect($page)), 'next_cursor' => $next]);
    }

    public function show(string $sale): JsonResponse
    {
        $tenantId = $this->tenantId();
        $row = DB::table('sales')->where('tenant_id', $tenantId)->where('id', $sale)->first();
        if (! $row) {
            throw new ApiException('not_found', 'No such sale.', 404);
        }
        $summary = $this->summaries(collect([$row]))[0];

        $refunds = DB::table('refunds')->where('tenant_id', $tenantId)->where('original_sale_id', $row->id)->orderBy('refunded_at')->get();
        $refundedQty = DB::table('refund_lines')->where('tenant_id', $tenantId)->whereIn('refund_id', $refunds->pluck('id')->all())
            ->groupBy('original_line_id')->selectRaw('original_line_id, SUM(quantity_milli) AS qty')->pluck('qty', 'original_line_id');
        $names = $this->names(collect($refunds->pluck('actor_user_id')->all()));

        $lines = DB::table('sale_lines')->where('tenant_id', $tenantId)->where('sale_id', $row->id)->orderBy('position')->get()
            ->map(fn ($l) => [
                'id' => $l->id, 'product_id' => $l->product_id, 'sku' => $l->sku, 'name' => $l->name,
                'quantity_milli' => (int) $l->quantity_milli, 'unit_price_minor' => (int) $l->unit_price_minor, 'discount_minor' => (int) $l->discount_minor,
                'tax_code' => $l->tax_code, 'tax_rate_bp' => (int) $l->tax_rate_bp, 'tax_inclusive' => (bool) $l->tax_inclusive,
                'tax_minor' => (int) $l->tax_minor, 'line_total_minor' => (int) $l->line_total_minor,
                'options' => isset($l->options) && $l->options ? array_column(json_decode($l->options, true) ?? [], 'name') : [],
                'note' => $l->note ?? null,
                'refunded_quantity_milli' => (int) ($refundedQty[$l->id] ?? 0),
            ])->values();

        return ApiResponse::ok([
            ...$summary,
            'subtotal_minor' => (int) $row->subtotal_minor,
            'change_minor' => (int) $row->change_minor,
            'shift_id' => $row->shift_id ?? null,
            'service_type' => $row->service_type ?? null,
            'lines' => $lines,
            'refunds' => $refunds->map(fn ($r) => [
                'id' => $r->id, 'receipt_number' => $r->receipt_number, 'reason' => $r->reason, 'note' => $r->note,
                'total_minor' => (int) $r->total_minor, 'tax_minor' => (int) $r->tax_minor,
                'refunded_at' => CarbonImmutable::parse($r->refunded_at, 'UTC')->toIso8601String(),
                'by' => $names[$r->actor_user_id] ?? null,
            ])->values(),
        ]);
    }

    /** @return array<string, string> user id => name */
    private function names(Collection $userIds): array
    {
        return DB::table('users')->whereIn('id', $userIds->filter()->unique()->values()->all())->pluck('name', 'id')->all();
    }

    /**
     * The list row for each sale: who, where, how paid (status now) and refunds.
     *
     * @return list<array<string, mixed>>
     */
    private function summaries(Collection $sales): array
    {
        if ($sales->isEmpty()) {
            return [];
        }
        $tenantId = $this->tenantId();
        $ids = $sales->pluck('id')->all();
        $names = $this->names($sales->pluck('actor_user_id'));
        $registers = DB::table('registers')->where('tenant_id', $tenantId)->whereIn('id', $sales->pluck('register_id')->unique()->all())->pluck('name', 'id');
        $branches = DB::table('branches')->where('tenant_id', $tenantId)->whereIn('id', $sales->pluck('branch_id')->unique()->all())->pluck('name', 'id');
        $devices = DB::table('devices')->where('tenant_id', $tenantId)->whereIn('id', $sales->pluck('device_id')->unique()->all())->pluck('name', 'id');
        $customers = DB::table('customers')->where('tenant_id', $tenantId)->whereIn('id', $sales->pluck('customer_id')->filter()->unique()->all())->pluck('name', 'id');
        $methods = DB::table('payment_methods')->where('tenant_id', $tenantId)->pluck('name', 'code');
        $payments = DB::table('sale_payments')->where('tenant_id', $tenantId)->whereIn('sale_id', $ids)->orderBy('id')->get()->groupBy('sale_id');
        $decisions = PaymentStatus::decisions($tenantId, $payments->flatten()->pluck('id')->all());
        $lineCounts = DB::table('sale_lines')->where('tenant_id', $tenantId)->whereIn('sale_id', $ids)->groupBy('sale_id')
            ->selectRaw('sale_id, COUNT(*) AS n')->pluck('n', 'sale_id');
        $refunded = DB::table('refunds')->where('tenant_id', $tenantId)->whereIn('original_sale_id', $ids)->groupBy('original_sale_id')
            ->selectRaw('original_sale_id, SUM(total_minor) AS total, COUNT(*) AS n')->get()->keyBy('original_sale_id');

        return $sales->map(function ($s) use ($names, $registers, $branches, $devices, $customers, $methods, $payments, $decisions, $lineCounts, $refunded) {
            $refundedMinor = (int) ($refunded[$s->id]->total ?? 0);

            return [
                'id' => $s->id,
                'receipt_number' => $s->receipt_number,
                'completed_at' => CarbonImmutable::parse($s->completed_at, 'UTC')->toIso8601String(),
                'branch' => $branches[$s->branch_id] ?? null,
                'register' => $registers[$s->register_id] ?? null,
                'device' => $devices[$s->device_id] ?? null,
                'cashier' => $names[$s->actor_user_id] ?? null,
                'customer' => $s->customer_id ? ($customers[$s->customer_id] ?? null) : null,
                'customer_id' => $s->customer_id,
                'table_label' => $s->table_label ?? null,
                'order_number' => isset($s->order_number) ? (int) $s->order_number : null,
                'currency' => $s->currency,
                'total_minor' => (int) $s->total_minor,
                'tax_minor' => (int) $s->tax_minor,
                'discount_minor' => (int) $s->discount_minor,
                'line_count' => (int) ($lineCounts[$s->id] ?? 0),
                'refunded_minor' => $refundedMinor,
                'refund_state' => $refundedMinor === 0 ? 'none' : ($refundedMinor >= (int) $s->total_minor ? 'full' : 'part'),
                'payments' => collect($payments[$s->id] ?? [])->map(function ($p) use ($methods, $decisions) {
                    $d = $decisions[$p->id] ?? null;

                    return [
                        'id' => $p->id, 'method_code' => $p->method_code, 'method' => $methods[$p->method_code] ?? $p->method_code,
                        'currency' => $p->currency, 'amount_minor' => (int) $p->amount_minor, 'reference' => $p->reference,
                        'recorded_status' => $p->status, 'status' => PaymentStatus::effective($p->status, $d?->outcome),
                        'confirmation_reference' => $d?->reference,
                    ];
                })->values()->all(),
            ];
        })->values()->all();
    }
}
