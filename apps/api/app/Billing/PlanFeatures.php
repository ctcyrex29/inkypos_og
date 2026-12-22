<?php

namespace App\Billing;

use App\Http\ApiException;
use App\Models\Subscription;
use App\Tenancy\TenantContext;

/**
 * What the current business's plan includes: plans.features (a list such as
 * "offline_sales", "multi_branch_reports") and plans.limits. Later features
 * (customer accounts, branch transfers…) are switched on per plan here, so
 * pages and endpoints ask one place.
 */
final class PlanFeatures
{
    private function subscription(): ?Subscription
    {
        $tenant = app(TenantContext::class)->tenant();

        return $tenant->subscription()->with('plan')->first();
    }

    public function has(string $feature): bool
    {
        return in_array($feature, $this->subscription()?->plan?->features ?? [], true);
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_values($this->subscription()?->plan?->features ?? []);
    }

    /** Refuses the request unless the plan includes the feature. */
    public function require(string $feature): void
    {
        if (! $this->has($feature)) {
            throw new ApiException('plan_limit_reached', 'Your plan does not include this. Upgrade to use it.', 402);
        }
    }
}
