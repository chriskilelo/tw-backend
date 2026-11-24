<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Concerns\ApiResponds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Auth\ForgotPasswordRequest;
use App\Http\Requests\Api\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

/**
 * FR-AUTH-011: request/complete a password reset. The completion path also
 * restores a locked account to Active and resets the failed-attempt
 * counter (FR-AUTH-009 acceptance criterion 2).
 */
class PasswordResetController extends Controller
{
    use ApiResponds;

    public function __construct(private readonly AuditService $auditService) {}

    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        Password::broker('users')->sendResetLink($request->only('email'));

        // Always return the same generic response regardless of whether the
        // email is registered, so this endpoint cannot be used to enumerate
        // accounts (FR-AUTH-007 AC2 principle applied to password reset).
        return $this->respondWithData([
            'message' => 'If that email address is registered, a password reset link has been sent.',
        ]);
    }

    /**
     * Completes both a password reset (FR-AUTH-011) and an account activation
     * (FR-AUTH-002). An account still pending activation may hold either an
     * activation token (72 hours) or, if it used Forgot password, a reset token
     * (60 minutes), so both brokers are tried for it, each with its own expiry.
     * Every other account accepts only a reset token.
     */
    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $credentials = $request->only('email', 'password', 'password_confirmation', 'token');

        $isPendingActivation = User::query()
            ->where('email', $request->input('email'))
            ->where('status', UserStatus::ActivationPending)
            ->exists();

        $brokers = $isPendingActivation ? ['activations', 'users'] : ['users'];

        foreach ($brokers as $broker) {
            $status = Password::broker($broker)->reset(
                $credentials,
                fn (User $user, string $password) => $this->completeReset($user, $password, $request->ip()),
            );

            if ($status !== Password::INVALID_TOKEN) {
                break;
            }
        }

        if ($status !== Password::PASSWORD_RESET) {
            return $this->respondWithErrors([__($status)], 422);
        }

        return $this->respondWithData(['message' => __($status)]);
    }

    private function completeReset(User $user, string $password, ?string $ipAddress): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
            'status' => UserStatus::Active,
            'failed_login_attempts' => 0,
        ])->save();

        // A used link of either kind must not work again.
        Password::broker('users')->deleteToken($user);
        Password::broker('activations')->deleteToken($user);

        DB::table('sessions')->where('user_id', $user->id)->delete();

        $this->auditService->record(
            $user,
            'user.password_reset.completed',
            User::class,
            $user->id,
            null,
            $ipAddress,
        );
    }
}
