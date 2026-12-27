<?php

namespace Tests\Feature;

use App\Domain\Access\RoutePermission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A route no area claims is closed to every role the permission matrix decides, so a screen built on one shows
 * its tab and then answers 403 (the email Campaigns tab did exactly that). Every workspace route must belong to
 * an area; only the platform's own, the public surface and the API-key surface stand outside.
 */
class RoutePermissionCoverageTest extends TestCase
{
    /** First segments that are not the workspace's: the platform owner, anonymous callers, API keys, the assistant handshake. */
    private const OUTSIDE = ['platform', 'super-admin', 'public', 'integrations-public', 'track', 'shared', 'l', 'oauth', 'mcp', 'revenue', 'visits', 'health', 'plans', 'stats', 'tenants', 'invoices', 'impersonations', 'project-questions-public'];

    public function test_every_workspace_route_belongs_to_an_area(): void
    {
        $unclaimed = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $middleware = implode(' ', $route->gatherMiddleware());

            if (! str_contains($middleware, 'auth:sanctum') && ! str_contains($middleware, 'Authenticate')) {
                continue;
            }

            $first = explode('/', substr($uri, 7))[0];

            if (in_array($first, self::OUTSIDE, true)) {
                continue;
            }

            $request = Request::create('/'.$uri, $route->methods()[0]);

            if (RoutePermission::for($request) === null) {
                $unclaimed[$first] = $first;
            }
        }

        $this->assertSame([], array_values($unclaimed), 'Routes no area claims (add the first segment to RoutePermission::AREAS): '.implode(', ', $unclaimed));
    }

    /** The form page's aftercare read is claimed by the tracking view permission, like the rest of a form's reads. */
    public function test_the_form_aftercare_route_belongs_to_tracking(): void
    {
        $id = '11111111-1111-4111-8111-111111111111';

        $this->assertSame('tracking.view', RoutePermission::for(Request::create("/api/v1/tracking/forms/{$id}/aftercare", 'GET')));
        $this->assertSame(RoutePermission::for(Request::create("/api/v1/tracking/forms/{$id}/analytics", 'GET')), RoutePermission::for(Request::create("/api/v1/tracking/forms/{$id}/aftercare", 'GET')));
    }
}
