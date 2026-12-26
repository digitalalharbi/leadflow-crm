<?php

namespace App\Http\Middleware;

use App\Domain\Leads\Presence;
use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in person's request is the evidence that someone is at the screen. Recorded in the cache (no database query),
 * so it never changes what a screen costs. A platform support session is not the person: it never marks them present.
 */
class RecordPresence
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->tenant_id !== null) {
            $token = $user->currentAccessToken();

            if (! ($token instanceof PersonalAccessToken && $token->name === ImpersonationController::TOKEN_NAME)) {
                Presence::touch($user);
            }
        }

        return $next($request);
    }
}
