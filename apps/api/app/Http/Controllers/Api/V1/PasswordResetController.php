<?php

namespace App\Http\Controllers\Api\V1;

use App\Accounts\AccountMail;
use App\Audit\Audit;
use App\Http\ApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\EmailInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Forgot password" for business managers: an emailed one-time link (see
 * AccountMail), then a new password. The same link also serves the "choose
 * your password" emails sent when Inkgenius creates an account or resets one.
 */
class PasswordResetController extends Controller
{
    /** POST /auth/forgot-password {email} — always says the same, so it cannot be used to find out which emails have accounts. */
    public function forgot(Request $request, AccountMail $mail): JsonResponse
    {
        EmailInput::normalise($request, 'email');
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);

        $user = User::where('email', $data['email'])->first();
        // At most one email every two minutes per account, so the form cannot be used to flood someone's inbox.
        $recent = $user && DB::table('password_reset_tokens')->where('email', $user->email)->where('created_at', '>', now()->subMinutes(2))->exists();
        if ($user && ! $recent && $user->memberships()->whereNull('deactivated_at')->exists()) {
            $mail->passwordReset($user);
            Audit::record('auth.password_reset_requested', $user, actor: $user);
        }

        return ApiResponse::ok(['sent' => true, 'message' => 'If that email has an InkyPOS account, a reset link is on its way. Check your inbox and spam folder.']);
    }

    /** POST /auth/reset-password {token, password} — sets the password and signs out every device. */
    public function reset(Request $request, AccountMail $mail): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:10', 'max:200'],
        ]);

        $user = DB::transaction(function () use ($data, $mail) {
            $row = DB::table('password_reset_tokens')->where('token', hash('sha256', $data['token']))->lockForUpdate()->first();
            if (! $row || ($row->expires_at !== null && now()->greaterThan($row->expires_at))) {
                throw new ApiException('invalid_token', 'This link has expired or was already used. Ask for a new one.', 422);
            }
            DB::table('password_reset_tokens')->where('email', $row->email)->delete();
            $user = User::where('email', $row->email)->first();
            if (! $user) {
                throw new ApiException('invalid_token', 'This link has expired or was already used. Ask for a new one.', 422);
            }

            $user->forceFill(['password' => $data['password'], 'password_must_change' => false])->save();
            $user->tokens()->delete();
            DB::table('refresh_tokens')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            Audit::record('auth.password_reset', $user, ['purpose' => $row->purpose], actor: $user);
            $mail->passwordChanged($user);

            return $user;
        });

        return ApiResponse::ok(['reset' => true, 'email' => $user->email]);
    }
}
