<?php

namespace App\Platform;

use App\Accounts\AccountMail;
use App\Audit\Audit;
use App\Auth\Role;
use App\Catalogue\Catalogue;
use App\Http\ApiException;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Deletes people and businesses on request (data-protection erasure, e.g. the
 * Cyber and Data Protection Act enforced by POTRAZ). Only Inkgenius
 * administrators may do it (PlatformPermission::DeleteAccounts).
 *
 * A person: every login, token and business membership is removed and the
 * account itself deleted. Where a business record still points at them (a
 * till they registered), the account is instead emptied of personal data
 * ("Deleted person", no email, no password), so the business's history stays whole.
 *
 * A business: every row it owns, in every table, then the business itself,
 * then the accounts of people who belonged to no other business.
 */
class AccountEraser
{
    public const DELETED_NAME = 'Deleted person';

    /** Deletes one person everywhere. Refused if they are the last manager who can sign in to a business that stays. */
    public function eraseUser(User $user, ?string $auditTenantId = null): void
    {
        $memberships = Membership::with('tenant')->where('user_id', $user->id)->get();
        foreach ($memberships as $m) {
            if ($m->role === Role::Manager && $user->email !== null && $this->isLastManager($m)) {
                throw new ApiException('validation_failed', "{$user->name} is the only manager who can sign in to {$m->tenant->name}. Add another manager there first, or delete the business.", 422);
            }
        }

        $contact = $user->email !== null ? ['email' => $user->email, 'name' => $user->name] : null;

        DB::transaction(function () use ($user, $memberships, $auditTenantId, $contact) {
            foreach ($memberships as $m) {
                $m->delete();
                // Tills drop the person (and their PIN) on their next sync.
                app(TenantContext::class)->run($m->tenant, fn () => app(Catalogue::class)->record('staff', $user->id));
            }
            $this->removeAccount($user);
            if ($contact) {
                // Sent once the deletion is committed (the outbox waits for the transaction).
                app(AccountMail::class)->accountDeleted($contact['email'], $contact['name']);
            }
            Audit::record('platform.user_deleted', null, ['user_id' => $user->id, 'businesses' => $memberships->pluck('tenant_id')->all()], tenantId: $auditTenantId);
        });
    }

    /** Deletes a business and everything it owns. */
    public function eraseBusiness(Tenant $tenant): void
    {
        $userIds = Membership::where('tenant_id', $tenant->id)->pluck('user_id')->all();
        $name = $tenant->name;
        $managers = app(AccountMail::class)->managerContacts($tenant);

        DB::transaction(function () use ($tenant, $userIds, $name, $managers) {
            foreach ($this->tenantTablesInDeleteOrder() as $table) {
                DB::table($table)->where('tenant_id', $tenant->id)->delete();
            }
            DB::table('tenants')->where('id', $tenant->id)->delete();

            foreach (User::whereIn('id', $userIds)->get() as $user) {
                if (! Membership::where('user_id', $user->id)->exists()) {
                    $this->removeAccount($user);
                }
            }
            foreach ($managers as $m) {
                app(AccountMail::class)->businessDeleted($m['email'], $m['name'], $name);
            }
            // Recorded without a business: the business's own log is gone with it.
            Audit::record('platform.business_deleted', null, ['tenant_id' => $tenant->id, 'name' => $name, 'people' => count($userIds)], tenantId: null);
        });
    }

    private function isLastManager(Membership $m): bool
    {
        return ! Membership::where('tenant_id', $m->tenant_id)->where('user_id', '!=', $m->user_id)
            ->where('role', Role::Manager->value)->whereNull('deactivated_at')
            ->whereHas('user', fn ($q) => $q->whereNotNull('email'))->exists();
    }

    private function removeAccount(User $user): void
    {
        $user->tokens()->delete();
        DB::table('known_sign_ins')->where('user_id', $user->id)->delete();
        if ($user->email !== null) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }
        DB::table('refresh_tokens')->where('user_id', $user->id)->delete();
        try {
            // A savepoint, so a refused delete does not spoil the surrounding transaction (Postgres).
            DB::transaction(fn () => $user->delete());
        } catch (QueryException) {
            $user->forceFill([
                'name' => self::DELETED_NAME,
                'email' => null,
                'password' => Str::random(64),
                'password_must_change' => false,
                'remember_token' => null,
            ])->save();
        }
    }

    /**
     * Every table with a tenant_id column (except tenants), children before the
     * tables they point at, worked out from the database's own foreign keys.
     *
     * @return list<string>
     */
    private function tenantTablesInDeleteOrder(): array
    {
        $tables = collect(Schema::getTableListing(schemaQualified: false))
            ->filter(fn (string $t) => $t !== 'tenants' && Schema::hasColumn($t, 'tenant_id'))
            ->values()->all();
        $parents = [];
        foreach ($tables as $t) {
            $parents[$t] = collect(Schema::getForeignKeys($t))->pluck('foreign_table')
                ->filter(fn ($p) => $p !== $t && in_array($p, $tables, true))->unique()->values()->all();
        }
        // Delete a table only once nothing left still points at it.
        $order = [];
        $left = $tables;
        while ($left) {
            $ready = array_values(array_filter($left, fn ($t) => ! collect($left)->contains(fn ($o) => $o !== $t && in_array($t, $parents[$o], true))));
            if (! $ready) {
                throw new \RuntimeException('Circular foreign keys between: '.implode(', ', $left));
            }
            $order = [...$order, ...$ready];
            $left = array_values(array_diff($left, $ready));
        }

        return $order;
    }
}
