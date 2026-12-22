<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\Audit;
use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Reports\Reports;
use App\Sales\PaymentStatus;
use App\Support\ApiResponse;
use App\Support\Cursor;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Payments a till recorded as "pending confirmation" (EcoCash, swipe, bank
 * transfer): GET /payments lists them by state, POST /payments/decisions marks
 * them received (confirmed) or not (failed), one or many at a time. A decision
 * can be changed later; every decision is audited.
 */
class PaymentConfirmationController extends Controller
{
    public const MAX_BATCH = 200;

    public function __construct(private readonly Reports $reports) {}

    private function tenantId(): string
    {
        return app(TenantContext::class)->id();
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'state' => ['nullable', Rule::in(['pending', 'confirmed', 'failed'])],
            'method_code' => ['nullable', 'string', 'max:32'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'cursor' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.Cursor::MAX_LIMIT],
        ]);
        $state = $data['state'] ?? 'pending';
        $limit = (int) ($data['limit'] ?? 100);

        $base = DB::table('sale_payments')
            ->join('sales', fn ($j) => $j->on('sales.id', '=', 'sale_payments.sale_id')->on('sales.tenant_id', '=', 'sale_payments.tenant_id'))
            ->leftJoin('payment_confirmations', fn ($j) => $j->on('payment_confirmations.sale_payment_id', '=', 'sale_payments.id')->on('payment_confirmations.tenant_id', '=', 'sale_payments.tenant_id'))
            ->where('sale_payments.tenant_id', $tenantId)
            ->where('sale_payments.status', PaymentStatus::PENDING);
        $state === 'pending' ? $base->whereNull('payment_confirmations.id') : $base->where('payment_confirmations.outcome', $state);
        if (! empty($data['method_code'])) {
            $base->where('sale_payments.method_code', $data['method_code']);
        }
        if (isset($data['from'])) {
            if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) >= Reports::MAX_DAYS) {
                throw new ApiException('validation_failed', 'Choose a period of at most '.Reports::MAX_DAYS.' days.', 422);
            }
            [$start, $end] = $this->reports->window($data['from'], $data['to']);
            $base->where('sales.completed_at', '>=', $start)->where('sales.completed_at', '<', $end);
        }

        // Totals for everything matching (not just this page), per currency.
        $totals = (clone $base)->groupBy('sale_payments.currency')
            ->selectRaw('sale_payments.currency AS currency, COUNT(*) AS count, SUM(sale_payments.amount_minor) AS amount_minor')
            ->get()->map(fn ($t) => ['currency' => $t->currency, 'count' => (int) $t->count, 'amount_minor' => (int) $t->amount_minor])->values();

        $rows = Cursor::apply($base, $data['cursor'] ?? null, $limit, 'sales.completed_at', 'sale_payments.id')->get([
            'sale_payments.id', 'sale_payments.sale_id', 'sale_payments.method_code', 'sale_payments.currency', 'sale_payments.amount_minor', 'sale_payments.reference',
            'sales.receipt_number', 'sales.completed_at', 'sales.register_id', 'sales.actor_user_id',
            'payment_confirmations.outcome', 'payment_confirmations.reference AS decision_reference', 'payment_confirmations.note AS decision_note',
            'payment_confirmations.decided_at', 'payment_confirmations.decided_by_user_id',
        ]);
        [$page, $next] = Cursor::page($rows, $limit, 'completed_at', 'id');
        $page = collect($page);
        $users = DB::table('users')->whereIn('id', $page->pluck('actor_user_id')->merge($page->pluck('decided_by_user_id'))->filter()->unique()->all())->pluck('name', 'id');
        $registers = DB::table('registers')->where('tenant_id', $tenantId)->whereIn('id', $page->pluck('register_id')->unique()->all())->pluck('name', 'id');
        $methods = DB::table('payment_methods')->where('tenant_id', $tenantId)->pluck('name', 'code');

        return ApiResponse::ok([
            'items' => $page->map(fn ($p) => [
                'id' => $p->id, 'sale_id' => $p->sale_id, 'receipt_number' => $p->receipt_number,
                'completed_at' => CarbonImmutable::parse($p->completed_at, 'UTC')->toIso8601String(),
                'method_code' => $p->method_code, 'method' => $methods[$p->method_code] ?? $p->method_code,
                'currency' => $p->currency, 'amount_minor' => (int) $p->amount_minor, 'reference' => $p->reference,
                'register' => $registers[$p->register_id] ?? null, 'cashier' => $users[$p->actor_user_id] ?? null,
                'status' => $p->outcome ?? PaymentStatus::PENDING,
                'decision' => $p->outcome ? [
                    'reference' => $p->decision_reference, 'note' => $p->decision_note,
                    'decided_at' => CarbonImmutable::parse($p->decided_at, 'UTC')->toIso8601String(),
                    'decided_by' => $users[$p->decided_by_user_id] ?? null,
                ] : null,
            ])->values(),
            'next_cursor' => $next,
            'totals' => $totals,
        ]);
    }

    public function decide(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'payment_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'payment_ids.*' => ['uuid', 'distinct'],
            'outcome' => ['required', Rule::in(['confirmed', 'failed', 'pending'])],
            'reference' => ['nullable', 'string', 'max:128'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $ids = array_map('strtolower', $data['payment_ids']);
        $payments = DB::table('sale_payments')->where('tenant_id', $tenantId)->whereIn('id', $ids)->get(['id', 'status', 'amount_minor', 'currency', 'method_code', 'sale_id']);
        if ($payments->count() !== count($ids)) {
            throw new ApiException('not_found', 'Some of those payments do not exist.', 404);
        }
        if ($payments->contains(fn ($p) => $p->status !== PaymentStatus::PENDING)) {
            throw new ApiException('validation_failed', 'Only payments waiting for confirmation can be confirmed or marked failed.', 422);
        }

        $userId = $request->user()->id;
        DB::transaction(function () use ($payments, $data, $tenantId, $userId) {
            $before = PaymentStatus::decisions($tenantId, $payments->pluck('id')->all());
            foreach ($payments as $p) {
                $previous = $before[$p->id]->outcome ?? PaymentStatus::PENDING;
                if ($data['outcome'] === 'pending') {
                    // Undo: back to waiting for confirmation.
                    DB::table('payment_confirmations')->where('tenant_id', $tenantId)->where('sale_payment_id', $p->id)->delete();
                } elseif (isset($before[$p->id])) {
                    DB::table('payment_confirmations')->where('tenant_id', $tenantId)->where('sale_payment_id', $p->id)->update([
                        'outcome' => $data['outcome'], 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
                        'decided_by_user_id' => $userId, 'decided_at' => now(), 'updated_at' => now(),
                    ]);
                } else {
                    DB::table('payment_confirmations')->insert([
                        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'sale_payment_id' => $p->id, 'outcome' => $data['outcome'],
                        'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
                        'decided_by_user_id' => $userId, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if ($previous !== $data['outcome']) {
                    Audit::record('payment.'.($data['outcome'] === 'pending' ? 'reopened' : $data['outcome']), null, [
                        'sale_payment_id' => $p->id, 'sale_id' => $p->sale_id, 'method_code' => $p->method_code,
                        'currency' => $p->currency, 'amount_minor' => (int) $p->amount_minor, 'previous' => $previous,
                        'reference' => $data['reference'] ?? null,
                    ]);
                }
            }
        });

        return ApiResponse::ok(['updated' => $payments->count(), 'outcome' => $data['outcome']]);
    }
}
