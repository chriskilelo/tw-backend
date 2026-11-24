<?php

namespace Tests;

use App\Http\Middleware\EnforceIdleTimeout;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sanctum's EnsureFrontendRequestsAreStateful only pushes the
        // session/CSRF middleware onto the 'api' stack for requests it can
        // identify as coming from the SPA frontend (Referer/Origin header
        // matching config('sanctum.stateful')). Simulate that here so
        // feature tests exercise the same session-cookie auth path a real
        // browser would (TDD-ADR-002).
        $this->withHeader('Referer', config('app.frontend_url'));

        // Many feature tests act as one signed-in user and move the clock on
        // by days between requests to reach a deadline or a stale threshold.
        // In a browser that is not one sitting, and the idle sign-out
        // (FR-AUTH-010) would end it. Tests/Feature/Auth/IdleTimeoutTest
        // switches the middleware back on to test it.
        $this->withoutMiddleware(EnforceIdleTimeout::class);
    }
}
