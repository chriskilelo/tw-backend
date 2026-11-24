<?php

use App\Enums\UserStatus;
use App\Jobs\SendAccountActivationEmail;
use App\Mail\AccountActivationMail;
use App\Models\User;
use App\Services\AdministrationService;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * Sends a real activation email through AdministrationService and returns
 * the token it carried, exactly as the new user would receive it.
 */
function activationTokenFor(User $user): string
{
    Queue::fake();

    app(AdministrationService::class)->sendActivationEmail($user);

    $token = null;
    Queue::assertPushed(SendAccountActivationEmail::class, function (SendAccountActivationEmail $job) use (&$token, $user): bool {
        $token = $job->token;

        return $job->email === $user->email;
    });

    return $token;
}

function completeActivation(User $user, string $token): TestResponse
{
    return test()->postJson('/api/v1/password/reset', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewPassword1',
        'password_confirmation' => 'NewPassword1',
    ]);
}

it('activates the account with a link opened 71 hours after it was sent (TC-FR-AUTH-002-E)', function () {
    $user = User::factory()->unverified()->create();
    $token = activationTokenFor($user);

    $this->travel(71)->hours();

    completeActivation($user, $token)->assertOk();
    expect($user->fresh()->status)->toBe(UserStatus::Active);
});

it('refuses an activation link once 72 hours have passed (TC-FR-AUTH-002-F)', function () {
    $user = User::factory()->unverified()->create();
    $token = activationTokenFor($user);

    $this->travel(73)->hours();

    completeActivation($user, $token)->assertStatus(422);
    expect($user->fresh()->status)->toBe(UserStatus::ActivationPending);
});

it('keeps activation tokens out of the password reset table (TC-FR-AUTH-002-G)', function () {
    $user = User::factory()->unverified()->create();
    activationTokenFor($user);

    $this->assertDatabaseHas('account_activation_tokens', ['email' => $user->email]);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
});

it('does not let an activation link be used twice (TC-FR-AUTH-002-H)', function () {
    $user = User::factory()->unverified()->create();
    $token = activationTokenFor($user);

    completeActivation($user, $token)->assertOk();
    completeActivation($user, $token)->assertStatus(422);

    $this->assertDatabaseMissing('account_activation_tokens', ['email' => $user->email]);
});

it('invalidates the earlier link when the activation email is resent (TC-FR-AUTH-002-I)', function () {
    $user = User::factory()->unverified()->create();
    $firstToken = activationTokenFor($user);
    $secondToken = activationTokenFor($user);

    completeActivation($user, $firstToken)->assertStatus(422);
    completeActivation($user, $secondToken)->assertOk();
});

it('lets a pending account activate through Forgot password, within that link\'s 60 minutes (TC-FR-AUTH-002-J)', function () {
    $user = User::factory()->unverified()->create();
    activationTokenFor($user);
    $resetToken = Password::broker('users')->createToken($user);

    completeActivation($user, $resetToken)->assertOk();
    expect($user->fresh()->status)->toBe(UserStatus::Active);
    $this->assertDatabaseMissing('account_activation_tokens', ['email' => $user->email]);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
});

it('still expires a Forgot password link for a pending account after 60 minutes (TC-FR-AUTH-011-G)', function () {
    $user = User::factory()->unverified()->create();
    $resetToken = Password::broker('users')->createToken($user);

    $this->travel(61)->minutes();

    completeActivation($user, $resetToken)->assertStatus(422);
});

it('does not accept an activation token for an account that is already active (TC-FR-AUTH-002-K)', function () {
    $user = User::factory()->create(['status' => UserStatus::Active]);
    $activationToken = Password::broker('activations')->createToken($user);

    completeActivation($user, $activationToken)->assertStatus(422);
});

it('keeps a password reset link for an active account at 60 minutes (TC-FR-AUTH-011-H)', function () {
    $user = User::factory()->create(['status' => UserStatus::Active]);
    $resetToken = Password::broker('users')->createToken($user);

    $this->travel(59)->minutes();
    completeActivation($user, $resetToken)->assertOk();

    $laterToken = Password::broker('users')->createToken($user);
    $this->travel(61)->minutes();
    completeActivation($user, $laterToken)->assertStatus(422);
});

it('tells the new user how long the activation link lasts (TC-FR-AUTH-002-L)', function () {
    $mail = new AccountActivationMail('new.user@example.test', 'abc123');

    $mail->assertSeeInText('It expires in 72 hours');
});
