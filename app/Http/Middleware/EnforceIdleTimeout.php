<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuditService;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * FR-AUTH-010: ends a session after 30 minutes without user interaction
 * (session.lifetime).
 *
 * The session's own lifetime is not enough on its own. Every request renews
 * it, and the frontend polls on a timer (the notification bell, the live
 * compliance board), so an untouched open tab used to stay signed in for
 * ever (UAT ISS-001). The frontend sends BACKGROUND_HEADER on a timed
 * request only when nobody has used the page since its previous request;
 * such requests are answered normally but do not count as activity. Any
 * other authenticated request does.
 *
 * Runs after auth:web, on requests that carry a session (the SPA's).
 */
class EnforceIdleTimeout
{
    public const BACKGROUND_HEADER = 'X-Background-Request';

    /** Response header naming why a session ended, so the sign-in page can say so. */
    public const ENDED_HEADER = 'X-Session-Ended';

    private const LAST_ACTIVITY_KEY = 'last_user_activity_at';

    public function __construct(private readonly AuditService $auditService) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $lastActivityAt = $session->get(self::LAST_ACTIVITY_KEY);
        $idleLimitSeconds = (int) config('session.lifetime') * 60;

        if (is_int($lastActivityAt) && now()->getTimestamp() - $lastActivityAt > $idleLimitSeconds) {
            return $this->endIdleSession($request, $user);
        }

        if ($lastActivityAt === null || ! $request->headers->has(self::BACKGROUND_HEADER)) {
            self::recordActivity($session);
        }

        return $next($request);
    }

    /** Called at sign-in too, so a new session starts its idle clock from that moment. */
    public static function recordActivity(Session $session): void
    {
        $session->put(self::LAST_ACTIVITY_KEY, now()->getTimestamp());
    }

    private function endIdleSession(Request $request, User $user): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $this->auditService->record($user, 'user.session.idle_timeout', User::class, $user->id, null, $request->ip());

        $minutes = (int) config('session.lifetime');

        return response()->json([
            'data' => null,
            'errors' => ["You were signed out after {$minutes} minutes without activity. Sign in again to continue."],
        ], Response::HTTP_UNAUTHORIZED, [self::ENDED_HEADER => 'idle']);
    }
}
