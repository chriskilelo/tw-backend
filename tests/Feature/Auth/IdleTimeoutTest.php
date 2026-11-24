<?php

use App\Http\Middleware\EnforceIdleTimeout;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

// Tests\TestCase switches the middleware off for every other test.
beforeEach(function () {
    $this->withMiddleware(EnforceIdleTimeout::class);
});

/** A timed request the frontend sends while nobody is using the page. */
function backgroundPoll(): TestResponse
{
    return test()->withHeader(EnforceIdleTimeout::BACKGROUND_HEADER, '1')->getJson('/api/v1/notifications?read=0');
}

it('ends a session left untouched for more than 30 minutes (TC-FR-AUTH-010-B)', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->getJson('/api/v1/me')->assertOk();

    $this->travel(31)->minutes();

    $this->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertHeader(EnforceIdleTimeout::ENDED_HEADER, 'idle')
        ->assertJsonPath('errors.0', 'You were signed out after 30 minutes without activity. Sign in again to continue.');

    $this->assertGuest('web');
    expect(AuditLog::where('user_id', $user->id)->where('action', 'user.session.idle_timeout')->count())->toBe(1);
});

it('does not let timed background requests keep an idle session alive (TC-FR-AUTH-010-C)', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->getJson('/api/v1/me')->assertOk();

    for ($poll = 1; $poll <= 3; $poll++) {
        $this->travel(10)->minutes();
        backgroundPoll()->assertOk();
    }

    $this->travel(1)->minutes();

    backgroundPoll()->assertUnauthorized()->assertHeader(EnforceIdleTimeout::ENDED_HEADER, 'idle');
    $this->assertGuest('web');
});

it('restarts the 30 minutes on every request made while the user is working (TC-FR-AUTH-010-D)', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->getJson('/api/v1/me')->assertOk();

    $this->travel(25)->minutes();
    $this->getJson('/api/v1/notifications?read=0')->assertOk();

    $this->travel(25)->minutes();
    $this->getJson('/api/v1/me')->assertOk();

    $this->assertAuthenticatedAs($user, 'web');
});

it('starts the idle clock at sign-in (TC-FR-AUTH-010-E)', function () {
    $user = User::factory()->create(['password' => Hash::make('CorrectHorse1')]);

    $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'CorrectHorse1'])->assertOk();

    $this->travel(29)->minutes();
    backgroundPoll()->assertOk();

    $this->travel(2)->minutes();
    backgroundPoll()->assertUnauthorized();
});
