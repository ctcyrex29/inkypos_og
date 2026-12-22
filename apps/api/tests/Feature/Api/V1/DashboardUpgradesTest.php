<?php

namespace Tests\Feature\Api\V1;

use App\Auth\Role;
use App\Billing\PlanFeatures;
use App\Catalogue\Catalogue;
use App\Models\Device;
use App\Models\Tenant;
use App\Models\User;
use App\Outbox\Outbox;
use App\Outbox\OutboxMail;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use stdClass;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Dashboard upgrades, phases 0–1: background tasks, outbox, plan features, sales list, payment confirmations, product import. */
class DashboardUpgradesTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $manager;

    /** @var array<string, string> */
    private array $headers;

    private Device $device;

    /** @var array<string, string> */
    private array $deviceHeaders;

    private stdClass $sale;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-23T12:00:00Z');
        $this->tenant = $this->makeTenant('Shop', 'growth');
        app(TenantContext::class)->run($this->tenant, fn () => app(Catalogue::class)->seedDefaults());
        $this->manager = $this->makeUser($this->tenant, Role::Manager);
        $this->headers = $this->userHeaders($this->manager, $this->tenant);
        ['device' => $this->device, 'secret' => $secret] = $this->makeDevice($this->tenant);
        $this->deviceHeaders = $this->deviceHeaders($this->device, $secret);

        // One sale: 3.00 cash and 2.60 by EcoCash, waiting for confirmation.
        $vectors = json_decode((string) file_get_contents(dirname(__DIR__, 6).'/packages/core/test-vectors/refund-events.v1.json'));
        $this->sale = json_decode(json_encode($vectors->sale));
        $this->sale->completed_at = '2026-10-21T09:15:00+02:00';
        $this->sale->change_minor = 0;
        $this->sale->payments = [
            (object) ['payment_id' => (string) Str::uuid7(), 'method_code' => 'cash', 'status' => 'recorded', 'currency' => 'USD', 'amount_minor' => 300, 'sale_currency_amount_minor' => 300],
            (object) ['payment_id' => (string) Str::uuid7(), 'method_code' => 'ecocash', 'status' => 'pending_confirmation', 'currency' => 'USD', 'amount_minor' => 260, 'sale_currency_amount_minor' => 260, 'reference' => 'MP261021.0915.A1'],
        ];
        $this->pushSale($this->sale);
    }

    private function pushSale(stdClass $sale): void
    {
        $event = [
            'schema_version' => 1, 'event_id' => (string) Str::uuid7(), 'event_type' => 'sale.completed', 'device_sequence' => ++$this->sequence,
            'occurred_at' => $sale->completed_at, 'tenant_id' => $this->device->tenant_id, 'branch_id' => $this->device->branch_id,
            'register_id' => $this->device->register_id, 'device_id' => $this->device->id, 'actor_user_id' => $this->manager->id,
            'aggregate_id' => $sale->sale_id, 'payload' => $sale,
        ];
        $ack = $this->postJson('/api/v1/sync/events', ['batch_id' => (string) Str::uuid7(), 'device_id' => $this->device->id, 'events' => [$event]], $this->deviceHeaders)
            ->assertOk()->json('data.acknowledgements.0');
        $this->assertSame('accepted', $ack['result'], json_encode($ack));
    }

    // ── Phase 0 ─────────────────────────────────────────────────────────────

    public function test_the_schedule_endpoint_is_off_without_a_token_and_runs_due_tasks_once(): void
    {
        config(['inkypos.schedule_token' => null]);
        $this->postJson('/api/v1/internal/run-schedule')->assertNotFound();

        config(['inkypos.schedule_token' => 'secret-schedule-token-123']);
        $this->postJson('/api/v1/internal/run-schedule', [], ['X-Schedule-Token' => 'wrong'])->assertStatus(401);

        $first = $this->postJson('/api/v1/internal/run-schedule', [], ['X-Schedule-Token' => 'secret-schedule-token-123'])->assertOk()->json('data.tasks');
        $this->assertSame('ran', $first['outbox.deliver']);
        $this->assertSame('ran', $first['tokens.prune']);

        // Called again at once: nothing is due yet.
        $again = $this->postJson('/api/v1/internal/run-schedule', [], ['X-Schedule-Token' => 'secret-schedule-token-123'])->assertOk()->json('data.tasks');
        $this->assertSame('skipped', $again['outbox.deliver']);

        // Six minutes later the outbox runs again, the daily tasks do not.
        Carbon::setTestNow(now()->addMinutes(6));
        $later = $this->postJson('/api/v1/internal/run-schedule', [], ['X-Schedule-Token' => 'secret-schedule-token-123'])->assertOk()->json('data.tasks');
        $this->assertSame('ran', $later['outbox.deliver']);
        $this->assertSame('skipped', $later['tokens.prune']);
    }

    public function test_the_outbox_logs_each_email_and_retries_until_it_gives_up(): void
    {
        Mail::fake();
        $outbox = app(Outbox::class);
        $id = $outbox->email('Rudo@Example.test', 'test', 'Hello', ['lines' => ['First line']], $this->tenant->id);
        Mail::assertSent(OutboxMail::class, fn ($m) => $m->hasTo('rudo@example.test'));
        $this->assertSame('sent', DB::table('outbox_messages')->where('id', $id)->value('status'));

        // A mail server that refuses everything.
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Connection refused'));
        $failing = $outbox->email('someone@example.test', 'test', 'Hi', ['lines' => ['x']]);
        $this->assertSame('pending', DB::table('outbox_messages')->where('id', $failing)->value('status'));
        for ($i = 0; $i < Outbox::MAX_ATTEMPTS; $i++) {
            $outbox->deliverPending();
        }
        $row = DB::table('outbox_messages')->where('id', $failing)->first();
        $this->assertSame('failed', $row->status);
        $this->assertSame(Outbox::MAX_ATTEMPTS, (int) $row->attempts);
        $this->assertNotNull($row->last_error);
    }

    public function test_plan_features_come_from_the_business_plan(): void
    {
        $starter = $this->makeTenant('Small', 'starter');
        $this->assertTrue(app(TenantContext::class)->run($this->tenant, fn () => app(PlanFeatures::class)->has('multi_branch_reports')));
        $this->assertFalse(app(TenantContext::class)->run($starter, fn () => app(PlanFeatures::class)->has('multi_branch_reports')));
    }

    // ── B1: sales list ──────────────────────────────────────────────────────

    public function test_the_sales_list_finds_receipts_and_shows_how_they_were_paid(): void
    {
        $list = $this->getJson('/api/v1/sales?from=2026-10-21&to=2026-10-21', $this->headers)->assertOk()->json('data');
        $this->assertCount(1, $list['items']);
        $row = $list['items'][0];
        $this->assertSame('T1-000010', $row['receipt_number']);
        $this->assertSame($this->manager->name, $row['cashier']);
        $this->assertSame(3, $row['line_count']);
        $this->assertSame('none', $row['refund_state']);
        $this->assertSame(['recorded', 'pending_confirmation'], array_column($row['payments'], 'status'));
        $this->assertNull($list['next_cursor']);

        // By receipt number, without a period; by payment type; out of the period.
        $this->assertCount(1, $this->getJson('/api/v1/sales?q=t1-0000', $this->headers)->assertOk()->json('data.items'));
        $this->assertCount(1, $this->getJson('/api/v1/sales?from=2026-10-21&to=2026-10-21&method_code=ecocash', $this->headers)->json('data.items'));
        $this->assertCount(0, $this->getJson('/api/v1/sales?from=2026-10-21&to=2026-10-21&method_code=card', $this->headers)->json('data.items'));
        $this->assertCount(0, $this->getJson('/api/v1/sales?from=2026-10-22&to=2026-10-22', $this->headers)->json('data.items'));
        $this->getJson('/api/v1/sales', $this->headers)->assertStatus(422);

        $detail = $this->getJson("/api/v1/sales/{$this->sale->sale_id}", $this->headers)->assertOk()->json('data');
        $this->assertSame('Sample bread 700g', $detail['lines'][0]['name']);
        $this->assertSame(560, $detail['total_minor']);
        $this->assertSame([], $detail['refunds']);
        $this->getJson('/api/v1/sales/'.Str::uuid7(), $this->headers)->assertNotFound();
    }

    public function test_the_sales_list_pages_with_a_cursor(): void
    {
        foreach (range(1, 4) as $n) {
            $sale = json_decode(json_encode($this->sale));
            $sale->sale_id = (string) Str::uuid7();
            $sale->receipt_number = 'T1-00002'.$n;
            $sale->completed_at = "2026-10-21T1{$n}:00:00+02:00";
            foreach ($sale->lines as $l) {
                $l->line_id = (string) Str::uuid7();
            }
            foreach ($sale->payments as $p) {
                $p->payment_id = (string) Str::uuid7();
            }
            foreach ($sale->stock_movements as $m) {
                $m->movement_id = (string) Str::uuid7();
            }
            $this->pushSale($sale);
        }
        $seen = [];
        $cursor = null;
        do {
            $page = $this->getJson('/api/v1/sales?'.http_build_query(array_filter(['from' => '2026-10-21', 'to' => '2026-10-21', 'limit' => 2, 'cursor' => $cursor])), $this->headers)->assertOk()->json('data');
            $seen = [...$seen, ...array_column($page['items'], 'receipt_number')];
            $cursor = $page['next_cursor'];
        } while ($cursor);
        $this->assertSame(['T1-000024', 'T1-000023', 'T1-000022', 'T1-000021', 'T1-000010'], $seen);
        $this->getJson('/api/v1/sales?from=2026-10-21&to=2026-10-21&cursor=garbage', $this->headers)->assertStatus(422);
    }

    public function test_another_business_cannot_see_these_sales(): void
    {
        $other = $this->makeTenant('Other', 'growth');
        $otherHeaders = $this->userHeaders($this->makeUser($other, Role::Manager), $other);
        $this->assertCount(0, $this->getJson('/api/v1/sales?q=T1', $otherHeaders)->assertOk()->json('data.items'));
        $this->getJson("/api/v1/sales/{$this->sale->sale_id}", $otherHeaders)->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/v1/payments', $otherHeaders)->assertOk()->json('data.items'));
        $ecocash = $this->sale->payments[1]->payment_id;
        $this->postJson('/api/v1/payments/decisions', ['payment_ids' => [$ecocash], 'outcome' => 'confirmed'], $otherHeaders)->assertNotFound();

        // Products: another business can neither change ours nor match them in an import.
        $ours = $this->postJson('/api/v1/products', ['sku' => 'OURS', 'name' => 'Ours', 'unit_price_minor' => 100, 'tax_code' => 'ZERO', 'tax_rate_bp' => 0, 'barcodes' => ['777']], $this->headers)->json('data.product_id');
        $this->postJson('/api/v1/products/bulk', ['product_ids' => [$ours], 'action' => 'set_active', 'active' => false], $otherHeaders)->assertNotFound();
        $rows = $this->import([['sku' => 'OURS', 'name' => 'Mine', 'price_minor' => 1], ['barcodes' => ['777'], 'name' => 'Theirs', 'price_minor' => 5]], true, $otherHeaders)->assertOk()->json('data.rows');
        $this->assertSame(['create', 'create'], array_column($rows, 'action'));
        $this->assertSame(100, (int) DB::table('products')->where('id', $ours)->value('unit_price_minor'));
        $this->assertTrue((bool) DB::table('products')->where('id', $ours)->value('active'));
    }

    public function test_cashiers_cannot_open_the_sales_list_or_confirm_payments(): void
    {
        $cashier = $this->userHeaders($this->makeUser($this->tenant, Role::Cashier), $this->tenant);
        $this->getJson('/api/v1/sales?q=T1', $cashier)->assertForbidden();
        $this->postJson('/api/v1/payments/decisions', ['payment_ids' => [$this->sale->payments[1]->payment_id], 'outcome' => 'confirmed'], $cashier)->assertForbidden();
    }

    // ── B2: payment confirmations ───────────────────────────────────────────

    public function test_pending_payments_are_confirmed_or_marked_failed_and_reports_follow(): void
    {
        $cash = $this->sale->payments[0]->payment_id;
        $ecocash = $this->sale->payments[1]->payment_id;

        $pending = $this->getJson('/api/v1/payments', $this->headers)->assertOk()->json('data');
        $this->assertSame([$ecocash], array_column($pending['items'], 'id'));
        $this->assertSame([['currency' => 'USD', 'count' => 1, 'amount_minor' => 260]], $pending['totals']);
        $this->assertSame('MP261021.0915.A1', $pending['items'][0]['reference']);

        // Only payments waiting for confirmation can be decided.
        $this->postJson('/api/v1/payments/decisions', ['payment_ids' => [$cash], 'outcome' => 'confirmed'], $this->headers)->assertStatus(422);

        $this->postJson('/api/v1/payments/decisions', ['payment_ids' => [$ecocash], 'outcome' => 'failed', 'note' => 'Not on statement'], $this->headers)
            ->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertCount(0, $this->getJson('/api/v1/payments', $this->headers)->json('data.items'));
        $failed = $this->getJson('/api/v1/payments?state=failed', $this->headers)->json('data.items');
        $this->assertSame('Not on statement', $failed[0]['decision']['note']);
        $this->assertSame($this->manager->name, $failed[0]['decision']['decided_by']);

        $report = $this->getJson('/api/v1/reports/sales?from=2026-10-21&to=2026-10-21', $this->headers)->json('data');
        $eco = collect($report['payments'])->firstWhere('method_code', 'ecocash');
        $this->assertSame(0, $eco['pending_minor']);
        $this->assertSame(260, $eco['failed_minor']);
        $this->assertSame('failed', $this->getJson("/api/v1/sales/{$this->sale->sale_id}", $this->headers)->json('data.payments.1.status'));
        // Failed money is not takings in the cash book.
        $cashbook = $this->getJson('/api/v1/cashbook?from=2026-10-21&to=2026-10-21', $this->headers)->assertOk()->json('data');
        $this->assertNull(collect($cashbook['entries'])->first(fn ($e) => $e['kind'] === 'takings' && $e['method'] === 'EcoCash'));

        // It turned up after all: confirmed, then reopened.
        $this->postJson('/api/v1/payments/decisions', ['payment_ids' => [$ecocash], 'outcome' => 'confirmed', 'reference' => 'STMT-88'], $this->headers)->assertOk();
        $eco = collect($this->getJson('/api/v1/reports/sales?from=2026-10-21&to=2026-10-21', $this->headers)->json('data.payments'))->firstWhere('method_code', 'ecocash');
        $this->assertSame([0, 0], [$eco['pending_minor'], $eco['failed_minor']]);
        $this->postJson('/api/v1/payments/decisions', ['payment_ids' => [$ecocash], 'outcome' => 'pending'], $this->headers)->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/payments', $this->headers)->json('data.items'));

        $actions = DB::table('audit_logs')->where('tenant_id', $this->tenant->id)->where('action', 'like', 'payment.%')->orderBy('created_at')->orderBy('id')->pluck('action')->all();
        $this->assertEqualsCanonicalizing(['payment.failed', 'payment.confirmed', 'payment.reopened'], $actions);
        // The till's record never changes.
        $this->assertSame('pending_confirmation', DB::table('sale_payments')->where('id', $ecocash)->value('status'));
    }

    // ── B3: product import and bulk changes ─────────────────────────────────

    private function import(array $rows, bool $dryRun, ?array $headers = null): TestResponse
    {
        return $this->postJson('/api/v1/products/import', ['rows' => $rows, 'dry_run' => $dryRun], $headers ?? $this->headers);
    }

    public function test_a_spreadsheet_is_checked_first_then_imported_all_at_once(): void
    {
        $this->postJson('/api/v1/products', ['sku' => 'MILK', 'name' => 'Milk 1L', 'unit_price_minor' => 95, 'tax_code' => 'ZERO', 'tax_rate_bp' => 0], $this->headers)->assertCreated();
        $this->postJson('/api/v1/products', ['sku' => 'BEANS', 'name' => 'Beans', 'unit_price_minor' => 150, 'tax_code' => 'ZERO', 'tax_rate_bp' => 0, 'barcodes' => ['6001'], 'cost_minor' => 70], $this->headers)->assertCreated();
        $rows = [
            ['name' => 'White bread 700g', 'price_minor' => 120, 'barcodes' => ['6009'], 'category' => 'Bakery', 'stock_milli' => 24000],
            ['sku' => 'MILK', 'price_minor' => 100],                                       // price change
            ['barcodes' => ['6001'], 'cost_minor' => 70],                                 // matched by barcode, nothing changes
            ['name' => 'Rice', 'unit' => 'kilogram', 'price_minor' => 180, 'category' => 'bakery'],
            ['name' => 'Oil', 'barcodes' => ['6009']],                                    // no price, barcode used on row 1
        ];

        $check = $this->import($rows, true)->assertOk()->json('data');
        $this->assertFalse($check['applied']);
        $this->assertSame(['create' => 2, 'update' => 1, 'unchanged' => 1, 'errors' => 1, 'new_categories' => ['Bakery']], $check['summary']);
        $this->assertSame(['create', 'update', 'unchanged', 'create', 'error'], array_column($check['rows'], 'action'));
        $this->assertSame('WHITE-BREAD-700G', $check['rows'][0]['sku']);
        $this->assertSame(['price'], $check['rows'][1]['changes']);
        $this->assertContains('A new product needs a price.', $check['rows'][4]['errors']);
        $this->assertContains('Barcode 6009 is also on row 1.', $check['rows'][4]['errors']);

        // With an error nothing is written.
        $this->import($rows, false)->assertStatus(422);
        $this->assertSame(2, DB::table('products')->where('tenant_id', $this->tenant->id)->count());

        array_pop($rows);
        $done = $this->import($rows, false)->assertOk()->json('data');
        $this->assertTrue($done['applied']);
        $products = DB::table('products')->where('tenant_id', $this->tenant->id)->get()->keyBy('sku');
        $this->assertCount(4, $products);
        $this->assertSame(100, (int) $products['MILK']->unit_price_minor);
        $this->assertSame('kg', $products['RICE']->unit);
        $bakery = DB::table('categories')->where('tenant_id', $this->tenant->id)->where('name', 'Bakery')->value('id');
        $this->assertSame($bakery, $products['WHITE-BREAD-700G']->category_id);
        $this->assertSame($bakery, $products['RICE']->category_id); // "bakery" matched the new category
        $this->assertSame(24000, (int) DB::table('stock_movements')->where('product_id', $products['WHITE-BREAD-700G']->id)->sum('quantity_delta_milli'));
        $this->assertSame(['6009'], DB::table('product_barcodes')->where('product_id', $products['WHITE-BREAD-700G']->id)->pluck('barcode')->all());

        // Importing the same file again changes nothing.
        $again = $this->import($rows, true)->json('data.summary');
        $this->assertSame([0, 0], [$again['create'], $again['update']]);
    }

    public function test_bulk_price_changes_round_up_and_reach_tills(): void
    {
        $a = $this->postJson('/api/v1/products', ['sku' => 'A', 'name' => 'A', 'unit_price_minor' => 120, 'tax_code' => 'VAT15', 'tax_rate_bp' => 1500], $this->headers)->json('data.product_id');
        $b = $this->postJson('/api/v1/products', ['sku' => 'B', 'name' => 'B', 'unit_price_minor' => 333, 'tax_code' => 'VAT15', 'tax_rate_bp' => 1500], $this->headers)->json('data.product_id');
        $before = (int) DB::table('catalogue_changes')->where('tenant_id', $this->tenant->id)->count();

        $this->postJson('/api/v1/products/bulk', ['product_ids' => [$a, $b], 'action' => 'price_percent', 'percent' => 10, 'round_to_minor' => 5], $this->headers)
            ->assertOk()->assertJsonPath('data.updated', 2);
        $prices = DB::table('products')->whereIn('id', [$a, $b])->pluck('unit_price_minor', 'sku')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(['A' => 135, 'B' => 370], $prices); // 132 → 135, 366.3 → 370
        $this->assertSame($before + 2, (int) DB::table('catalogue_changes')->where('tenant_id', $this->tenant->id)->count());

        $this->postJson('/api/v1/products/bulk', ['product_ids' => [$a], 'action' => 'set_active', 'active' => false], $this->headers)->assertOk();
        $this->assertFalse((bool) DB::table('products')->where('id', $a)->value('active'));
        $this->postJson('/api/v1/products/bulk', ['product_ids' => [(string) Str::uuid7()], 'action' => 'set_active', 'active' => true], $this->headers)->assertNotFound();
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'products.bulk_updated')->count());
    }
}
