<?php

namespace Tests\Feature;

use App\Domain\Access\AccessResolver;
use App\Domain\Access\RoutePermission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * The gate, tried on every route there is. A role that does not hold the permission a route asks for must get a 403 from
 * it, whatever the route is for (settings, exports, report links, keys, agents). Two ways to say it:
 * - a role built with the narrowest grant (the dashboard and nothing else) opens nothing but the paths open to every signed-in
 *   person and the dashboard's own reads, and the list of those is written below;
 * - each built-in role with a table of permissions is refused on every route that asks for one it does not hold.
 * Routes are read from the router, so a route added tomorrow outside the gate fails here.
 */
class RouteGateHoldsForEveryRouteTest extends TestCase
{
    use RefreshDatabase;

    /** Paths open to everyone signed in (`RoutePermission::OPEN` and the person's own profile), plus what the dashboard grant opens. */
    private const OPEN_PREFIXES = ['auth/', 'notifications', 'exports', 'whatsapp/capability', 'email/capability', 'email/mailboxes', 'roles', 'billing', 'branding', 'dashboard'];

    /** @return list<array{string,string,string}> method, uri, url */
    private function routes(): array
    {
        $out = [];

        foreach (app('router')->getRoutes()->getRoutes() as $r) {
            /** @var Route $r */
            $uri = $r->uri();

            if (! str_starts_with($uri, 'api/v1/') || ! in_array('auth:sanctum', $r->gatherMiddleware(), true)
                || str_starts_with($uri, 'api/v1/super-admin') || str_starts_with($uri, 'api/v1/platform/') || str_contains($uri, 'logout')) {
                continue;
            }

            foreach (array_diff($r->methods(), ['HEAD']) as $method) {
                $out[] = [$method, substr($uri, 7), '/'.preg_replace('/\{[^}]+\}/', '11111111-1111-4111-8111-111111111111', $uri)];
            }
        }

        return $out;
    }

    private function asCall(User $user, string $method, string $url): int
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->json($method, $url, [])->getStatusCode();
    }

    public function test_a_role_with_the_narrowest_grant_opens_nothing_but_what_is_open_to_everyone(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Gate Narrow A');
        $this->provisionTenant('Gate Narrow B');

        $roleId = $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', ['name' => 'ضيق', 'base_role' => 'manager', 'project_scoped' => false, 'grants' => ['dashboard' => ['view']]])->assertCreated()->json('data.role.id');
        $narrow = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$narrow->uuid}", ['access_role_id' => $roleId])->assertOk();
        $narrow = $narrow->fresh();

        $opened = [];
        $checked = 0;

        foreach ($this->routes() as [$method, $path, $url]) {
            $status = $this->asCall($narrow, $method, $url);
            $checked++;

            if (! in_array($status, [403, 404], true) && ! array_filter(self::OPEN_PREFIXES, fn (string $p) => str_starts_with($path, $p))) {
                $opened[] = "{$status} {$method} {$path}";
            }
        }

        $this->assertGreaterThan(500, $checked, 'the whole route table was tried');
        $this->assertSame([], $opened, 'a role holding only the dashboard opened: '.implode(', ', $opened));
    }

    public function test_every_role_with_a_permission_table_is_refused_on_every_route_that_asks_for_one_it_does_not_hold(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Gate Table A');
        $this->provisionTenant('Gate Table B');
        $slipped = [];
        $refusals = 0;

        foreach (['marketing_manager', 'sales_manager', 'project_manager', 'finance', 'client_viewer', 'broker_viewer'] as $role) {
            $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
            $access = AccessResolver::resolve($user, null);

            foreach ($this->routes() as [$method, $path, $url]) {
                $request = Request::create($url, $method);
                $needs = RoutePermission::for($request);

                if ($needs === '') {
                    continue;
                }

                $request->setUserResolver(fn () => $user);
                $allowed = $needs !== null && ($access->has($needs) || array_filter(RoutePermission::alsoGrantedBy($request), fn (string $p) => $access->has($p)) !== []);

                if ($allowed) {
                    continue;
                }

                $status = $this->asCall($user, $method, $url);
                $refusals++;

                if ($status !== 403 && $status !== 404) {
                    $slipped[] = "{$role} {$status} {$method} {$path} needs ".var_export($needs, true);
                }
            }
        }

        $this->assertGreaterThan(2000, $refusals);
        $this->assertSame([], $slipped, 'a role without the permission got through: '.implode('; ', $slipped));
    }
}
