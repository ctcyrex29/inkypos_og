<?php

namespace App\Sales;

use Illuminate\Support\Facades\DB;

/**
 * A payment's status now: what the till recorded, unless a manager has since
 * confirmed it (money received) or marked it failed (it never arrived). The
 * till's sale_payments row is never changed; decisions live in payment_confirmations.
 */
final class PaymentStatus
{
    public const PENDING = 'pending_confirmation';

    /**
     * Decisions for these payments, by sale_payment_id.
     *
     * @param  list<string>  $paymentIds
     * @return array<string, object{outcome: string, reference: ?string, note: ?string, decided_at: string, decided_by_user_id: string}>
     */
    public static function decisions(string $tenantId, array $paymentIds): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($paymentIds)), 500) as $chunk) {
            foreach (DB::table('payment_confirmations')->where('tenant_id', $tenantId)->whereIn('sale_payment_id', $chunk)->get() as $row) {
                $found[$row->sale_payment_id] = $row;
            }
        }

        return $found;
    }

    /** recorded | pending_confirmation | confirmed | failed */
    public static function effective(string $recorded, ?string $outcome): string
    {
        return $recorded === self::PENDING && $outcome !== null ? $outcome : $recorded;
    }
}
