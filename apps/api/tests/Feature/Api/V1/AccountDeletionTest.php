<?php

namespace Tests\Feature\Api\V1;

use App\Auth\Role;
use App\Models\Membership;
use App\Models\PlatformUser;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\AccountEraser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Deleting people and businesses on request (POTRAZ / data protection), by Inkgenius administrators only. */
class AccountDeletionTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['administrator', 'support', 'accounts'] as $role) {
            PlatformUser::create(['name' => ucfirst($role), 'email' => "{$role}@inkgenius.test", 'password' => 'correct horse battery', 'role' => $role]);
        }
    }

    /** @return array<string, string> */
    private function as(string $role): array
    {
        $token = $this->postJson('/api/v1/platform/auth/login', ['email' => "{$role}@inkgenius.test", 'password' => 'correct horse battery'])->assertOk()->json('data.access_token');

        return ['Authorization' => "Bearer {$token}"];
    }

    /** A business with a manager, a cashier, a till, a sale, products and stock. @return array{tenant: Tenant, manager: User, cashier: User} */
    private function busyBusiness(string $email): array
    {
        $signup = $this->postJson('/api/v1/auth/signup', [
            'business_name' => 'Shop '.$email, 'name' => 'Tendai', 'email' => $email, 'password' => 'a long enough password', 'device_name' => 'x',
        ])->assertCreated();
        $tenant = Tenant::findOrFail($signup->json('data.memberships.0.tenant_id'));
        $tenant->forceFill(['status' => 'active'])->save();
        $manager = User::where('email', $email)->firstOrFail();
        $headers = $this->userHeaders($manager, $tenant);
        $cashier = $this->postJson('/api/v1/staff', ['name' => 'Rudo', 'role' => 'cashier', 'pin' => '2468'], $headers)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/products', ['sku' => 'BREAD', 'name' => 'Bread', 'unit_price_minor' => 120, 'tax_code' => 'VAT15', 'tax_rate_bp' => 1500, 'barcodes' => ['600']], $headers)->assertCreated();
        ['device' => $device, 'secret' => $secret] = $this->makeDevice($tenant, null, $manager);

        $vectors = json_decode((string) file_get_contents(dirname(__DIR__, 6).'/packages/core/test-vectors/refund-events.v1.json'));
        $sale = $vectors->sale;
        $sale->sale_id = (string) Str::uuid7();
        foreach ([...$sale->lines, ...$sale->payments, ...$sale->stock_movements] as $row) {
            foreach (['line_id', 'payment_id', 'movement_id'] as $key) {
                if (isset($row->{$key})) {
                    $row->{$key} = (string) Str::uuid7();
                }
            }
        }
        $event = [
            'schema_version' => 1, 'event_id' => (string) Str::uuid7(), 'event_type' => 'sale.completed', 'device_sequence' => 1,
            'occurred_at' => $sale->completed_at, 'tenant_id' => $tenant->id, 'branch_id' => $device->branch_id, 'register_id' => $device->register_id,
            'device_id' => $device->id, 'actor_user_id' => $manager->id, 'aggregate_id' => $sale->sale_id, 'payload' => $sale,
        ];
        $this->postJson('/api/v1/sync/events', ['batch_id' => (string) Str::uuid7(), 'device_id' => $device->id, 'events' => [$event]], $this->deviceHeaders($device, $secret))
            ->assertOk()->assertJsonPath('data.acknowledgements.0.result', 'accepted');

        return ['tenant' => $tenant, 'manager' => $manager, 'cashier' => User::findOrFail($cashier)];
    }

    /** Rows anywhere in the database that belong to a business. */
    private function rowsOf(string $tenantId): int
    {
        return collect(Schema::getTableListing(schemaQualified: false))
            ->filter(fn ($t) => Schema::hasColumn($t, 'tenant_id'))
            ->sum(fn ($t) => DB::table($t)->where('tenant_id', $tenantId)->count());
    }

    public function test_only_administrators_can_delete_and_the_business_name_must_be_typed(): void
    {
        ['tenant' => $t] = $this->busyBusiness('a@shop.test');
        foreach (['support', 'accounts'] as $role) {
            $this->deleteJson("/api/v1/platform/businesses/{$t->id}", ['confirm_name' => $t->name], $this->as($role))->assertForbidden();
        }
        $admin = $this->as('administrator');
        $this->deleteJson("/api/v1/platform/businesses/{$t->id}", ['confirm_name' => 'shop'], $admin)->assertStatus(422);
        // A business's own manager cannot reach the platform route at all.
        $this->assertNotNull(Tenant::find($t->id));
        $this->assertContains('accounts.delete', $this->getJson('/api/v1/platform/me', $admin)->json('data.permissions'));
        $this->assertNotContains('accounts.delete', $this->getJson('/api/v1/platform/me', $this->as('accounts'))->json('data.permissions'));
    }

    public function test_deleting_a_business_removes_everything_it_owns_and_nothing_else(): void
    {
        ['tenant' => $gone, 'manager' => $goneManager, 'cashier' => $goneCashier] = $this->busyBusiness('gone@shop.test');
        ['tenant' => $kept, 'manager' => $keptManager] = $this->busyBusiness('kept@shop.test');
        // Someone who works at both businesses keeps their account.
        Membership::create(['tenant_id' => $gone->id, 'user_id' => $keptManager->id, 'role' => Role::Manager]);
        $keptRows = $this->rowsOf($kept->id);
        $this->assertGreaterThan(20, $this->rowsOf($gone->id));

        $this->deleteJson("/api/v1/platform/businesses/{$gone->id}", ['confirm_name' => $gone->name], $this->as('administrator'))->assertOk();

        $this->assertNull(Tenant::find($gone->id));
        $this->assertSame(0, $this->rowsOf($gone->id));
        $this->assertSame($keptRows, $this->rowsOf($kept->id));
        $this->assertNull(User::find($goneCashier->id));
        $this->assertFalse(User::where('email', 'gone@shop.test')->exists(), 'no personal data left');
        $this->assertNotNull(User::find($keptManager->id));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $goneManager->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->whereNull('tenant_id')->where('action', 'platform.business_deleted')->count());
        // The business's tills are signed out with it.
        $this->postJson('/api/v1/auth/login', ['email' => 'gone@shop.test', 'password' => 'a long enough password', 'device_name' => 'x'])->assertStatus(401);
    }

    public function test_deleting_a_person_removes_them_from_every_business_and_tills(): void
    {
        ['tenant' => $t, 'manager' => $manager, 'cashier' => $cashier] = $this->busyBusiness('m@shop.test');
        $admin = $this->as('administrator');

        // The only manager who can sign in cannot be deleted while the business stays.
        $this->deleteJson("/api/v1/platform/businesses/{$t->id}/staff/{$manager->id}", [], $admin)->assertStatus(422);

        $before = DB::table('catalogue_changes')->where('tenant_id', $t->id)->count();
        $this->deleteJson("/api/v1/platform/businesses/{$t->id}/staff/{$cashier->id}", [], $admin)->assertOk();
        $this->assertNull(User::find($cashier->id));
        $this->assertFalse(Membership::where('user_id', $cashier->id)->exists());
        $this->assertSame($before + 1, DB::table('catalogue_changes')->where('tenant_id', $t->id)->count());
        $this->deleteJson("/api/v1/platform/businesses/{$t->id}/staff/{$cashier->id}", [], $admin)->assertNotFound();

        // With a second manager, the first can go. They registered the till, so the account is emptied, not removed.
        $second = $this->makeUser($t, Role::Manager);
        $this->deleteJson("/api/v1/platform/businesses/{$t->id}/staff/{$manager->id}", [], $admin)->assertOk();
        $left = User::findOrFail($manager->id);
        $this->assertSame([AccountEraser::DELETED_NAME, null], [$left->name, $left->email]);
        $this->assertFalse(Membership::where('user_id', $manager->id)->exists());
        $this->postJson('/api/v1/auth/login', ['email' => 'm@shop.test', 'password' => 'a long enough password', 'device_name' => 'x'])->assertStatus(401);
        // The sale they rang up is still in the books.
        $this->assertSame(1, DB::table('sales')->where('tenant_id', $t->id)->count());
        $this->assertNotNull(User::find($second->id));
    }
}
