<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The platform console (every route under /super-admin, any method) answers 404 to every role of a workspace, in
 * either of two workspaces, and nobody signed in gets 401 or 404 (never data, never a server error). A 403 would admit the route exists.
 */
class PlatformConsoleClosedToWorkspaceRolesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string,string}> */
    private function consoleRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/super-admin')) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $found[] = [$method, '/'.preg_replace('/\{[^}]+\}/', '00000000-0000-4000-8000-000000000001', $route->uri())];
            }
        }

        return $found;
    }

    public function test_every_console_route_is_a_404_for_every_workspace_role(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Console A');
        $b = $this->provisionTenant('Console B');
        $routes = $this->consoleRoutes();
        $this->assertGreaterThan(30, count($routes), 'the sweep must find the console routes');
        $wrong = [];

        foreach ([$a, $b] as $t) {
            foreach (Role::tenantRoles() as $role) {
                $user = $role === 'admin' ? $t['admin'] : User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);

                foreach ($routes as [$method, $uri]) {
                    $this->app['auth']->forgetGuards();
                    $status = $this->actingAs($user)->json($method, $uri, [])->getStatusCode();

                    if ($status !== 404) {
                        $wrong[] = "{$role} {$method} {$uri} -> {$status}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($wrong)));
    }

    public function test_nobody_signed_in_gets_nothing(): void
    {
        $this->provisionTenant('Console Anonymous');

        foreach ($this->consoleRoutes() as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $this->assertContains($this->json($method, $uri, [])->getStatusCode(), [401, 404], "{$method} {$uri}");
        }
    }
}
