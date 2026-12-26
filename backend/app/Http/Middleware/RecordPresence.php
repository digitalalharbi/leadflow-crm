<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Presence is observed, not only declared: a signed-in person's last request is the evidence that someone is at the
 * screen. Written at most once every few minutes per person, as a bare update (no model events, no updated_at), so
 * the cost on a request is one comparison. A platform support session is not the person: it never marks them present.
 */
class RecordPresence
{
    public const REFRESH_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->tenant_id !== null && (! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinutes(self::REFRESH_MINUTES)))) {
            $token = $user->currentAccessToken();

            if (! ($token instanceof PersonalAccessToken && $token->name === ImpersonationController::TOKEN_NAME)) {
                DB::table('users')->where('id', $user->id)->update(['last_seen_at' => now()]);
                $user->setAttribute('last_seen_at', now());
                $user->syncOriginalAttribute('last_seen_at');
            }
        }

        return $next($request);
    }
}
