<?php

namespace Tests\Feature\Api\V1;

use App\Models\PlatformUser;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Account and security emails: welcome, activated, forgot/reset password, password changed, new sign-in, deletions. */
class AccountEmailsTest extends TestCase
{
    use RefreshDatabase;

    private function signup(string $email = 'tendai@shop.test'): Tenant
    {
        $r = $this->postJson('/api/v1/auth/signup', [
            'business_name' => 'Mbare Hardware', 'name' => 'Tendai Moyo', 'email' => $email, 'password' => 'a long enough password', 'device_name' => 'Chrome on Windows',
        ], ['User-Agent' => 'Browser A'])->assertCreated();

        return Tenant::findOrFail($r->json('data.memberships.0.tenant_id'));
    }

    /** @return list<string> templates sent to $email, oldest first */
    private function sent(string $email): array
    {
        return DB::table('outbox_messages')->where('recipient', $email)->orderBy('created_at')->orderBy('id')->pluck('template')->all();
    }

    private function linkToken(string $email, string $template): string
    {
        $payload = json_decode((string) DB::table('outbox_messages')->where('recipient', $email)->where('template', $template)->latest('created_at')->value('payload'), true);
        parse_str((string) parse_url($payload['action']['url'], PHP_URL_QUERY), $q);

        return (string) $q['token'];
    }

    private function login(string $email, string $password, string $device, string $agent): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'device_name' => $device], ['User-Agent' => $agent]);
    }

    public function test_welcome_activation_and_new_sign_in_emails(): void
    {
        $tenant = $this->signup();
        $this->assertSame(['account.welcome'], $this->sent('tendai@shop.test'));
        $this->assertSame('sent', DB::table('outbox_messages')->value('status'));
        $this->assertStringContainsString('activate', DB::table('outbox_messages')->value('payload'));

        // The device used to sign up is known: signing in from it again sends nothing.
        $this->login('tendai@shop.test', 'a long enough password', 'Chrome on Windows', 'Browser A')->assertOk();
        $this->assertSame(['account.welcome'], $this->sent('tendai@shop.test'));
        // A new device does; a wrong password does not.
        $this->login('tendai@shop.test', 'wrong password!!', 'Samsung A15', 'Browser B')->assertUnauthorized();
        $this->login('tendai@shop.test', 'a long enough password', 'Samsung A15', 'Browser B')->assertOk();
        $this->login('tendai@shop.test', 'a long enough password', 'Samsung A15', 'Browser B')->assertOk();
        $this->assertSame(['account.welcome', 'security.new_sign_in'], $this->sent('tendai@shop.test'));
        $this->assertStringContainsString('Samsung A15', DB::table('outbox_messages')->where('template', 'security.new_sign_in')->value('payload'));

        $admin = PlatformUser::create(['name' => 'Admin', 'email' => 'admin@inkgenius.test', 'password' => 'correct horse battery', 'role' => 'administrator']);
        $token = $this->postJson('/api/v1/platform/auth/login', ['email' => $admin->email, 'password' => 'correct horse battery'])->json('data.access_token');
        $this->postJson("/api/v1/platform/businesses/{$tenant->id}/activate", [], ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->postJson("/api/v1/platform/businesses/{$tenant->id}/activate", [], ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->assertSame(1, DB::table('outbox_messages')->where('template', 'account.business_activated')->count(), 'activating twice emails once');

        // Deleting the business tells its manager.
        $this->deleteJson("/api/v1/platform/businesses/{$tenant->id}", ['confirm_name' => 'Mbare Hardware'], ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->assertContains('account.business_deleted', $this->sent('tendai@shop.test'));
        $this->assertSame(0, DB::table('known_sign_ins')->count());
    }

    public function test_forgot_and_reset_password(): void
    {
        $this->signup();
        $session = $this->login('tendai@shop.test', 'a long enough password', 'Chrome on Windows', 'Browser A')->json('data.tokens.access_token');

        // The same answer for an unknown email, and nothing sent.
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@shop.test'])->assertOk()->json('data.message');
        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'Tendai@Shop.test'])->assertOk()->json('data.message');
        $this->assertSame($unknown, $known);
        $this->assertSame([], $this->sent('nobody@shop.test'));
        // Asking again at once does not send a second email.
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'tendai@shop.test'])->assertOk();
        $this->assertSame(1, DB::table('outbox_messages')->where('template', 'account.password_reset')->count());

        $token = $this->linkToken('tendai@shop.test', 'account.password_reset');
        $this->assertNotSame($token, DB::table('password_reset_tokens')->value('token'), 'only a hash is stored');
        $this->postJson('/api/v1/auth/reset-password', ['token' => 'wrong', 'password' => 'a brand new password'])->assertStatus(422);
        $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'short'])->assertStatus(422);
        $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'a brand new password'])->assertOk()->assertJsonPath('data.email', 'tendai@shop.test');
        $this->postJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'another new password'])->assertStatus(422);

        $this->assertContains('security.password_changed', $this->sent('tendai@shop.test'));
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$session}"])->assertUnauthorized();
        $this->login('tendai@shop.test', 'a long enough password', 'Chrome on Windows', 'Browser A')->assertUnauthorized();
        $this->login('tendai@shop.test', 'a brand new password', 'Chrome on Windows', 'Browser A')->assertOk();

        // An expired link does not work.
        DB::table('password_reset_tokens')->delete();
        $this->travel(3)->minutes();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'tendai@shop.test'])->assertOk();
        $late = $this->linkToken('tendai@shop.test', 'account.password_reset');
        $this->travel(61)->minutes();
        $this->postJson('/api/v1/auth/reset-password', ['token' => $late, 'password' => 'a brand new password 2'])->assertStatus(422);
    }

    public function test_changing_password_and_accounts_made_by_inkgenius(): void
    {
        $this->signup();
        $session = $this->login('tendai@shop.test', 'a long enough password', 'Chrome on Windows', 'Browser A')->json('data.tokens.access_token');
        $this->postJson('/api/v1/me/password', ['current_password' => 'a long enough password', 'password' => 'a brand new password'], ['Authorization' => "Bearer {$session}"])->assertOk();
        $this->assertContains('security.password_changed', $this->sent('tendai@shop.test'));

        $admin = PlatformUser::create(['name' => 'Admin', 'email' => 'admin@inkgenius.test', 'password' => 'correct horse battery', 'role' => 'administrator']);
        $token = $this->postJson('/api/v1/platform/auth/login', ['email' => $admin->email, 'password' => 'correct horse battery'])->json('data.access_token');
        $h = ['Authorization' => "Bearer {$token}"];
        $created = $this->postJson('/api/v1/platform/businesses', ['business_name' => 'Rudo Bakery', 'business_type' => 'retail', 'manager_name' => 'Rudo', 'manager_email' => 'rudo@bakery.test'], $h)->assertCreated();
        $this->assertSame(['account.created'], $this->sent('rudo@bakery.test'));
        $payload = DB::table('outbox_messages')->where('recipient', 'rudo@bakery.test')->value('payload');
        $this->assertStringNotContainsString((string) $created->json('data.temporary_password'), $payload, 'never a password in an email');

        // Rudo sets their own password from the link and is not asked to change it again.
        $this->postJson('/api/v1/auth/reset-password', ['token' => $this->linkToken('rudo@bakery.test', 'account.created'), 'password' => 'rudo chose this one'])->assertOk();
        $this->assertFalse((bool) User::where('email', 'rudo@bakery.test')->value('password_must_change'));

        $tenant = $created->json('data.business.id');
        $rudo = User::where('email', 'rudo@bakery.test')->value('id');
        $this->postJson("/api/v1/platform/businesses/{$tenant}/staff/{$rudo}/reset-password", [], $h)->assertOk();
        $this->assertContains('account.password_reset_by_support', $this->sent('rudo@bakery.test'));
    }

    public function test_a_mail_server_failure_never_blocks_sign_in(): void
    {
        $this->signup();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));
        $this->login('tendai@shop.test', 'a long enough password', 'New phone', 'Browser C')->assertOk();
        $this->assertSame('pending', DB::table('outbox_messages')->where('template', 'security.new_sign_in')->value('status'));
    }
}
