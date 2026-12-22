<?php

namespace App\Http\Controllers\Api\V1;

use App\Audit\Audit;
use App\Catalogue\Catalogue;
use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Register;
use App\Models\Tenant;
use App\Support\ApiResponse;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Branches and registers. All queries are tenant-scoped by BelongsToTenant. */
class StructureController extends Controller
{
    /** Resolved on every use: controllers, services and middleware can outlive a request (route caching, Octane). */
    private function context(): TenantContext
    {
        return app(TenantContext::class);
    }

    public function branches(): JsonResponse
    {
        return ApiResponse::ok(Branch::orderBy('code')->get()->map->toApi()->values());
    }

    public function createBranch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:16', 'alpha_dash',
                Rule::unique('branches')->where('tenant_id', $this->context()->id())],
        ]);

        $branch = DB::transaction(function () use ($data) {
            $this->lockTenant();
            $this->assertWithinLimit('max_branches', Branch::count(), 'branches');
            $branch = Branch::create($data);
            app(Catalogue::class)->record('branch', $branch->id);
            Audit::record('branch.created', $branch);

            return $branch;
        });

        return ApiResponse::ok($branch->toApi(), 201);
    }

    public function registers(): JsonResponse
    {
        return ApiResponse::ok(Register::with('activeDevice')->orderBy('code')->get()->map->toApi()->values());
    }

    public function createRegister(Request $request, Branch $branch): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:16', 'alpha_dash',
                Rule::unique('registers')->where('tenant_id', $this->context()->id())->where('branch_id', $branch->id)],
        ]);

        $register = DB::transaction(function () use ($data, $branch) {
            $this->lockTenant();
            $this->assertWithinLimit('max_registers', Register::count(), 'registers');
            $register = Register::create([...$data, 'branch_id' => $branch->id]);
            app(Catalogue::class)->record('register', $register->id);
            Audit::record('register.created', $register);

            return $register;
        });

        return ApiResponse::ok($register->toApi(), 201);
    }

    /**
     * Serialises plan-limit checks for one business: two requests at once cannot both pass.
     * (Postgres refuses FOR UPDATE on a COUNT, so the business row is locked instead.)
     */
    private function lockTenant(): void
    {
        Tenant::whereKey($this->context()->id())->lockForUpdate()->first();
    }

    private function assertWithinLimit(string $limit, int $current, string $what): void
    {
        $subscription = $this->context()->tenant()->subscription()->with('plan')->first();
        if (! $subscription?->isEntitled()) {
            throw ApiException::subscriptionInactive();
        }
        if ($current >= $subscription->plan->limit($limit)) {
            throw ApiException::planLimit($what);
        }
    }
}
