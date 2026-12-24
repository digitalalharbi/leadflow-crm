<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every HTTP door of the API is one of exactly three kinds, and a new route cannot become a fourth by accident:
 *
 *   a workspace route   signed in, tenant bound, company and project limits resolved, permission decided, support
 *                       sessions guarded, and (unless it is on the short list a closed account must still reach)
 *                       the workspace's own status and plan checked;
 *   a platform route    signed in as the platform owner;
 *   a declared door     reachable without a session, each with the secret, signature or token that stands in for
 *                       one, and a rate limit when it writes.
 *
 * A route that is none of these fails here until someone decides which it is, in the open, in this file.
 */
class RouteGroupGuardsTest extends TestCase
{
    private const WORKSPACE = ['Authenticate:sanctum', 'ResolveTenantContext', 'ResolveCompanyContext', 'ResolveProjectScope', 'EnforcePermissions', 'GuardSupportSession', 'HideRestrictedFields'];

    /** What a suspended or unpaid workspace must still reach: signing out, who am I, its own bill. */
    private const REACHABLE_WHEN_CLOSED = ['api/v1/auth/', 'api/v1/billing'];

    /** Doors with no session. Pattern => what stands in for the session. */
    private const PUBLIC = [
        '#^api/health$#' => 'nothing to protect: liveness only',
        '#^api/v1/auth/(login|providers|password/(forgot|reset|links/.+)|email/verify|google/(redirect|callback|complete))$#' => 'credentials, a one-time link, or the provider handshake',
        '#^api/v1/branding$#' => 'public brand of a host name: no workspace data',
        '#^api/v1/platform/auth/login$#' => 'credentials, platform owner only',
        '#^api/v1/oauth/(clients|token|ads/\{platform\}/callback|mailbox/\{provider\}/callback)$#' => 'RFC 7591 registration, the code exchange, and the state-checked provider callbacks',
        '#^api/v1/integrations/(webhooks/\{key\}/leads|sheets/\{uuid\}/ping/\{token\}|snapchat/webhook/\{key\}|github/webhook/\{key\}|email/inbound/\{secret\}|wsla/webhook/\{uuid\}/\{secret\}|calls/twilio/\{integrationUuid\}/status)$#' => 'a secret in the address or a signature, per connection',
        '#^api/v1/integrations/(meta|whatsapp|linkedin)/(webhook|data-deletion|deauthorize)$#' => 'the provider signature, checked against the app secret',
        '#^api/v1/integrations/meta/data-deletion/\{code\}$#' => 'an unguessable status code',
        '#^api/v1/public/(contact|plans|form-assets/\{name\}|calendar/\{token\}\.ics|landing/\{token\}|landing/\{token\}/submit|invitations/\{token\}|invitations/\{token\}/accept)$#' => 'the front door, or a token naming one page, feed or invitation',
        '#^api/v1/shared/reports/\{token\}(/export)?$#' => 'a 40 character link token, optional password',
        '#^api/v1/public/external/(sdk\.js|\{key\}/(submit|webhook))$#' => 'the SDK is a static script; submit needs a key whose Origin list admits the caller, webhook an HMAC signature over the body; both throttled and every refusal on the key is one answer',
        '#^api/v1/track/\{token\}$#' => 'a tracking token naming one page',
    ];

    /** Routes the API-key middleware guards instead of a session: the key carries one workspace and named scopes. */
    private const KEYED = '#^api/v1/public/#';

    /** @return array<int,LaravelRoute> */
    private function api(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/')));
    }

    /** @return array<int,string> middleware class basenames, with a parameter kept (Authenticate:sanctum) */
    private function middleware(LaravelRoute $route): array
    {
        return array_map(fn ($m) => is_string($m) ? (str_contains($m, '\\') ? substr($m, strrpos($m, '\\') + 1) : $m) : 'closure', app('router')->gatherRouteMiddleware($route));
    }

    private function isPublicDoor(string $uri): bool
    {
        foreach (array_keys(self::PUBLIC) as $pattern) {
            if (preg_match($pattern, $uri)) {
                return true;
            }
        }

        return false;
    }

    public function test_every_route_is_a_workspace_route_a_platform_route_or_a_declared_door(): void
    {
        $problems = [];

        foreach ($this->api() as $route) {
            $uri = $route->uri();
            $mw = $this->middleware($route);
            $signedIn = in_array('Authenticate:sanctum', $mw, true);
            $keyed = (bool) array_filter($mw, fn ($m) => str_starts_with($m, 'AuthenticateApiKey'));

            if ($keyed) {
                if (! preg_match(self::KEYED, $uri)) {
                    $problems[] = "{$uri}: an API-key route outside /public";
                }

                continue;
            }

            if (! $signedIn) {
                if (! $this->isPublicDoor($uri)) {
                    $problems[] = "{$uri}: reachable without a session and not declared in PUBLIC";
                }

                continue;
            }

            // Realtime channel authorisation: signed in, and every channel's own rule (routes/channels.php) decides, pinned by
            // ALeadArrivesWhileYouAreLookingTest and BackgroundScopeRegressionTest.
            if ($uri === 'api/broadcasting/auth') {
                continue;
            }

            if (str_starts_with($uri, 'api/v1/platform/')) {
                in_array('EnsurePlatformSession', $mw, true) || $problems[] = "{$uri}: a platform route without EnsurePlatformSession";

                continue;
            }

            if (str_starts_with($uri, 'api/v1/super-admin/')) {
                in_array('EnsureSuperAdmin', $mw, true) || $problems[] = "{$uri}: a super-admin route without EnsureSuperAdmin";

                continue;
            }

            $need = self::WORKSPACE;

            if (! $this->reachableWhenClosed($uri)) {
                $need = [...$need, 'EnsureTenantIsActive', 'EnforceEntitlements'];
            }

            foreach (array_diff($need, $mw) as $missing) {
                $problems[] = "{$uri}: a signed-in route without {$missing}";
            }
        }

        $this->assertSame([], $problems, "Routes outside the three kinds:\n".implode("\n", $problems));
    }

    public function test_every_declared_door_still_exists(): void
    {
        $uris = array_map(fn (LaravelRoute $r) => $r->uri(), $this->api());

        foreach (array_keys(self::PUBLIC) as $pattern) {
            $this->assertNotEmpty(array_filter($uris, fn ($u) => preg_match($pattern, $u)), "The declared door {$pattern} matches no route: remove it, a stale allowance is a hole waiting.");
        }
    }

    public function test_a_door_without_a_session_that_writes_is_rate_limited(): void
    {
        $open = [];

        foreach ($this->api() as $route) {
            $mw = $this->middleware($route);

            if (in_array('Authenticate:sanctum', $mw, true) || str_starts_with($route->uri(), 'api/v1/platform/') && ! in_array('POST', $route->methods(), true)) {
                continue;
            }

            if (array_filter($mw, fn ($m) => str_starts_with($m, 'AuthenticateApiKey'))) {
                continue;
            }

            $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [];
            $limited = (bool) array_filter($mw, fn ($m) => str_starts_with($m, 'ThrottleRequests') || str_starts_with($m, 'throttle'));

            if ($writes && ! $limited) {
                $open[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $open, "Unauthenticated writes with no rate limit:\n".implode("\n", $open));
    }

    public function test_the_short_list_a_closed_account_may_reach_is_only_what_it_needs(): void
    {
        $reachable = [];

        foreach ($this->api() as $route) {
            $mw = $this->middleware($route);

            if (in_array('Authenticate:sanctum', $mw, true) && in_array('EnforcePermissions', $mw, true) && ! in_array('EnsureTenantIsActive', $mw, true) && ! in_array('EnsureSuperAdmin', $mw, true)) {
                $reachable[] = $route->uri();
            }
        }

        $this->assertNotEmpty($reachable);

        foreach ($reachable as $uri) {
            $this->assertTrue($this->reachableWhenClosed($uri), "{$uri} skips the workspace status check but is not on the closed-account list.");
        }
    }

    private function reachableWhenClosed(string $uri): bool
    {
        foreach (self::REACHABLE_WHEN_CLOSED as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
