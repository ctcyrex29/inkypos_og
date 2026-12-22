<?php

namespace App\Accounts;

use App\Auth\Role;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Outbox\Outbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Account and security emails for business people (managers who sign in with
 * an email). Each goes through the outbox, so there is a log of what was sent,
 * and is retried if the mail server is down. None of them ever contains a
 * password: password emails carry a one-time link instead.
 */
final class AccountMail
{
    /** How long a "forgot password" link works. */
    public const RESET_MINUTES = 60;

    /** How long a "set your password" link for a new or reset account works. */
    public const SETUP_DAYS = 7;

    public function __construct(private readonly Outbox $outbox) {}

    /** After a business registers itself. */
    public function welcome(User $manager, Tenant $tenant): void
    {
        $pending = $tenant->status === 'pending';
        $this->send($manager, 'account.welcome', 'Welcome to InkyPOS', [
            'heading' => "Welcome to InkyPOS, {$this->first($manager)}",
            'lines' => [
                "{$tenant->name} is registered and you are its manager.",
                $pending
                    ? 'Inkgenius Technologies will check and activate your business, usually within one working day. We will email you as soon as it is active; until then you can add products and staff, but tills cannot start selling.'
                    : 'You can add products and staff now, then set up a till on your phone or tablet.',
            ],
            'action' => ['label' => 'Open your back office', 'url' => $this->url('/login')],
        ], $tenant->id);
    }

    /** When Inkgenius activates a business: to every manager who signs in with an email. */
    public function activated(Tenant $tenant): void
    {
        foreach ($this->managers($tenant) as $manager) {
            $this->send($manager, 'account.business_activated', "{$tenant->name} is active on InkyPOS", [
                'heading' => 'Your business is active',
                'lines' => [
                    "Good news, {$this->first($manager)}: Inkgenius Technologies has activated {$tenant->name}.",
                    'Tills can now start selling. Set one up from Tills in your back office, then sign in on the till with your PIN.',
                ],
                'action' => ['label' => 'Open your back office', 'url' => $this->url('/login')],
            ], $tenant->id);
        }
    }

    /** "Forgot password": a link that lets them choose a new one. */
    public function passwordReset(User $user): void
    {
        $link = $this->link($user, 'reset', now()->addMinutes(self::RESET_MINUTES));
        $this->send($user, 'account.password_reset', 'Reset your InkyPOS password', [
            'heading' => 'Reset your password',
            'lines' => [
                "Hi {$this->first($user)}, someone asked to reset the password for your InkyPOS account.",
                'The link works once, for '.self::RESET_MINUTES.' minutes. If it was not you, ignore this email: your password stays the same.',
            ],
            'action' => ['label' => 'Choose a new password', 'url' => $link],
        ]);
    }

    /**
     * A new account made by Inkgenius, or a password Inkgenius support reset:
     * the person can set their own password from this link instead of waiting
     * for the temporary one to be passed on.
     */
    public function setPassword(User $user, Tenant $tenant, bool $newAccount): void
    {
        $link = $this->link($user, 'setup', now()->addDays(self::SETUP_DAYS));
        $this->send($user, $newAccount ? 'account.created' : 'account.password_reset_by_support', $newAccount ? "Your InkyPOS account for {$tenant->name}" : 'Your InkyPOS password was reset', [
            'heading' => $newAccount ? 'Your InkyPOS account is ready' : 'Your password was reset',
            'lines' => [
                $newAccount
                    ? "Hi {$this->first($user)}, Inkgenius Technologies has set up {$tenant->name} on InkyPOS with you as its manager."
                    : "Hi {$this->first($user)}, Inkgenius Technologies support reset your InkyPOS password, and every device was signed out.",
                'Choose your own password with the button below (the link works once, for '.self::SETUP_DAYS.' days), or sign in with the temporary password Inkgenius gave you.',
                $newAccount ? '' : 'If you did not ask for this, contact Inkgenius Technologies straight away.',
            ],
            'action' => ['label' => 'Choose your password', 'url' => $link],
        ], $tenant->id);
    }

    public function passwordChanged(User $user): void
    {
        $this->send($user, 'security.password_changed', 'Your InkyPOS password was changed', [
            'heading' => 'Your password was changed',
            'lines' => [
                "Hi {$this->first($user)}, the password for your InkyPOS account was just changed, and other devices were signed out.",
                'If this was not you, reset your password now and contact Inkgenius Technologies.',
            ],
            'action' => ['label' => 'Reset my password', 'url' => $this->url('/forgot-password')],
        ]);
    }

    /**
     * A sign-in from a device or browser not seen before. The first sign-in of
     * an account is only remembered (nothing to compare it to yet).
     */
    public function signedIn(User $user, string $deviceName, ?string $userAgent, ?string $ip): void
    {
        $fingerprint = hash('sha256', mb_strtolower(trim($deviceName)).'|'.(string) $userAgent);
        $known = DB::table('known_sign_ins')->where('user_id', $user->id);
        $isNew = ! (clone $known)->where('fingerprint', $fingerprint)->exists();
        $isFirst = ! (clone $known)->exists();
        if ($isNew) {
            DB::table('known_sign_ins')->insert(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'fingerprint' => $fingerprint, 'created_at' => now(), 'last_seen_at' => now()]);
        } else {
            (clone $known)->where('fingerprint', $fingerprint)->update(['last_seen_at' => now()]);
        }
        if (! $isNew || $isFirst) {
            return;
        }
        $this->send($user, 'security.new_sign_in', 'New sign-in to your InkyPOS account', [
            'heading' => 'New sign-in',
            'lines' => [
                "Hi {$this->first($user)}, your InkyPOS account was just signed in to from a device we have not seen before.",
                'Device: '.mb_substr($deviceName, 0, 100).($ip ? " · Network address: {$ip}" : '').' · '.now()->timezone('Africa/Harare')->format('j M Y, H:i').' (Harare time)',
                'If this was you, there is nothing to do. If not, reset your password now: that signs out every device.',
            ],
            'action' => ['label' => 'Reset my password', 'url' => $this->url('/forgot-password')],
        ]);
    }

    /** After an Administrator deletes a person's account (call before the email is erased). */
    public function accountDeleted(string $email, string $name): void
    {
        $this->outbox->email($email, 'account.deleted', 'Your InkyPOS account was deleted', [
            'heading' => 'Your account was deleted',
            'lines' => [
                "Hi {$this->firstOf($name)}, as requested, Inkgenius Technologies has deleted your InkyPOS account: your sign-in, PIN and personal details are gone.",
                'Sales you made stay in the business\'s books without your name, as the law requires. If you did not ask for this, contact Inkgenius Technologies.',
            ],
        ]);
    }

    /** After an Administrator deletes a business: to its managers (collect them before erasing). */
    public function businessDeleted(string $email, string $name, string $businessName): void
    {
        $this->outbox->email($email, 'account.business_deleted', "{$businessName} was deleted from InkyPOS", [
            'heading' => 'Your business was deleted',
            'lines' => [
                "Hi {$this->firstOf($name)}, as requested, Inkgenius Technologies has deleted {$businessName} from InkyPOS, with its sales, products, stock, customers and tills.",
                'Its tills no longer work. If you did not ask for this, contact Inkgenius Technologies straight away.',
            ],
        ]);
    }

    /** @return list<array{email: string, name: string}> */
    public function managerContacts(Tenant $tenant): array
    {
        return array_map(fn (User $u) => ['email' => (string) $u->email, 'name' => $u->name], $this->managers($tenant));
    }

    /** @return list<User> */
    private function managers(Tenant $tenant): array
    {
        return Membership::with('user')->where('tenant_id', $tenant->id)->where('role', Role::Manager->value)->whereNull('deactivated_at')->get()
            ->map(fn (Membership $m) => $m->user)->filter(fn (?User $u) => $u?->email !== null)->values()->all();
    }

    /** Creates a one-time password link (replacing any earlier one for this email). Only a hash of the token is stored. */
    private function link(User $user, string $purpose, \DateTimeInterface $expires): string
    {
        $token = Str::random(48);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => hash('sha256', $token), 'purpose' => $purpose, 'created_at' => now(), 'expires_at' => $expires],
        );

        return $this->url('/reset-password?token='.$token);
    }

    /** @param array{heading?: string, lines: list<string>, action?: array{label: string, url: string}} $content */
    private function send(User $user, string $template, string $subject, array $content, ?string $tenantId = null): void
    {
        if ($user->email === null) {
            return;
        }
        $content['lines'] = array_values(array_filter($content['lines'], fn (string $l) => $l !== ''));
        $this->outbox->email($user->email, $template, $subject, $content, $tenantId);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('inkypos.web_url'), '/').$path;
    }

    private function first(User $user): string
    {
        return $this->firstOf($user->name);
    }

    private function firstOf(string $name): string
    {
        return Str::before(trim($name), ' ') ?: 'there';
    }
}
