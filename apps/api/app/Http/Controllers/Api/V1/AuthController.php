<?php

namespace App\Http\Controllers\Api\V1;

use App\Accounts\AccountMail;
use App\Audit\Audit;
use App\Auth\TokenIssuer;
use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\EmailInput;
use App\Tenancy\TenantProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(private readonly TokenIssuer $tokens, private readonly AccountMail $mail) {}

    /**
     * Creates a business, its first manager and a trial subscription. The business
     * waits for Inkgenius Technologies to activate it (unless activation is switched
     * off for local development); until then it cannot enrol tills or sell.
     */
    public function signup(Request $request, TenantProvisioner $provisioner): JsonResponse
    {
        EmailInput::normalise($request, 'email');
        $data = $request->validate([
            'business_name' => ['required', 'string', 'min:2', 'max:120'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:254', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10', 'max:200'],
            'device_name' => ['required', 'string', 'max:100'],
            'business_type' => ['sometimes', Rule::in(Tenant::BUSINESS_TYPES)],
        ]);

        $status = config('inkypos.signup.requires_activation') ? 'pending' : 'active';
        [$user, $tokens] = DB::transaction(function () use ($data, $provisioner, $status) {
            ['tenant' => $tenant, 'manager' => $user] = $provisioner->create($data['business_name'], $data['name'], $data['email'], $data['password'], $status, $data['business_type'] ?? 'retail');

            $tokens = $this->tokens->issue($user, $data['device_name']);
            $this->mail->welcome($user, $tenant);
            // Remember this device, so later sign-ins from it are not reported as new.
            $this->mail->signedIn($user, $data['device_name'], request()->userAgent(), request()->ip());

            return [$user, $tokens];
        });

        return ApiResponse::ok($this->session($user, $tokens), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $user = User::where('email', strtolower($data['email']))->first();
        // Do equivalent bcrypt work for unknown emails so timing does not reveal which emails exist.
        $valid = $user ? Hash::check($data['password'], $user->password) : (bool) Hash::make($data['password']) && false;

        if (! $user || ! $valid) {
            Audit::record('auth.login_failed', metadata: ['email' => strtolower($data['email'])]);

            throw ApiException::unauthenticated('Invalid email or password.');
        }

        $tokens = DB::transaction(function () use ($user, $data, $request) {
            Audit::record('auth.login', $user, actor: $user);
            $this->mail->signedIn($user, $data['device_name'], $request->userAgent(), $request->ip());

            return $this->tokens->issue($user, $data['device_name']);
        });

        return ApiResponse::ok($this->session($user, $tokens));
    }

    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['refresh_token' => ['required', 'string', 'max:200']]);

        return ApiResponse::ok(['tokens' => $this->tokens->refresh($data['refresh_token'])]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var PersonalAccessToken $token */
        $token = $request->user()->currentAccessToken();
        $this->tokens->revokeForAccessToken($token);

        return ApiResponse::ok(['revoked' => true]);
    }

    /**
     * POST /me/password — the signed-in person sets a new password. Required after a
     * temporary password; every other session is signed out, this one stays.
     */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'min:10', 'max:200', 'different:current_password'],
        ]);
        if (! Hash::check($data['current_password'], (string) $user->password)) {
            Audit::record('auth.password_change_failed', $user, actor: $user);

            throw ValidationException::withMessages(['current_password' => ['Your current password is not right.']]);
        }

        DB::transaction(function () use ($user, $data, $request) {
            $user->forceFill(['password' => $data['password'], 'password_must_change' => false])->save();
            $this->tokens->revokeOtherSessions($user, $request->user()->currentAccessToken());
            Audit::record('auth.password_changed', $user, actor: $user);
            $this->mail->passwordChanged($user);
        });

        return ApiResponse::ok(['user' => $user->toApi(), 'memberships' => $user->membershipsForApi()]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::ok(['user' => $user->toApi(), 'memberships' => $user->membershipsForApi()]);
    }

    /**
     * @param  array<string, string>  $tokens
     * @return array<string, mixed>
     */
    private function session(User $user, array $tokens): array
    {
        return ['user' => $user->toApi(), 'memberships' => $user->membershipsForApi(), 'tokens' => $tokens];
    }
}
