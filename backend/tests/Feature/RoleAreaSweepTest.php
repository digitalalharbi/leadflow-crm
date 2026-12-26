<?php

namespace Tests\Feature;

use App\Domain\Access\RoutePermission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Role by area, against every real route. Whatever a screen shows or hides, the server answers.
 * A sales rep never reaches users or integrations, and may read but never change settings; a client or broker window reaches none of the
 * management areas either. Every parameterless GET route of those areas is asked, as each role, in a workspace
 * that also has a second one beside it.
 */
class RoleAreaSweepTest extends TestCase
{
    use RefreshDatabase;

    private const MANAGEMENT = ['users', 'integrations'];

    private const NEVER_EXTERNAL = ['users', 'settings', 'integrations', 'audit', 'automation'];

    /** @return list<array{string,string}> [uri, area] */
    private function routes(array $areas, string $method = 'GET'): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/') || ! in_array($method, $route->methods(), true) || str_contains($uri, '{')) {
                continue;
            }

            if (! str_contains(implode(' ', $route->gatherMiddleware()), 'auth:sanctum')) {
                continue;
            }

            $area = RoutePermission::for(Request::create('/'.$uri, $method));

            if ($area !== null && in_array(explode('.', $area)[0], $areas, true)) {
                $found[] = ['/'.$uri, $area];
            }
        }

        return $found;
    }

    private function sweep(User $user, array $areas, string $method = 'GET'): array
    {
        $open = [];
        $this->actingAs($user);

        foreach ($this->routes($areas, $method) as [$uri, $area]) {
            $status = $this->json($method, $uri)->getStatusCode();

            if ($status >= 500 || ! in_array($status, [401, 403, 404], true)) {
                $open[] = "$uri ($area) -> $status";
            }
        }

        return $open;
    }

    public function test_a_sales_rep_reaches_no_management_route(): void
    {
        $a = $this->provisionTenant('Sweep A');
        $this->provisionTenant('Sweep B');
        $rep = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);

        $this->assertNotEmpty($this->routes(self::MANAGEMENT), 'the sweep found no routes to ask');
        $this->assertSame([], $this->sweep($rep, self::MANAGEMENT));
    }

    public function test_a_sales_rep_cannot_change_any_setting(): void
    {
        $a = $this->provisionTenant('Sweep A');
        $this->provisionTenant('Sweep B');
        $rep = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);

        $this->assertNotEmpty($this->routes(['settings'], 'PATCH'), 'the sweep found no routes to ask');

        foreach (['PATCH', 'PUT', 'POST', 'DELETE'] as $method) {
            $this->assertSame([], $this->sweep($rep, ['settings'], $method), $method);
        }
    }

    public function test_client_and_broker_windows_reach_no_management_route(): void
    {
        $a = $this->provisionTenant('Sweep A');
        $this->provisionTenant('Sweep B');

        foreach ([Role::ClientViewer, Role::BrokerViewer] as $role) {
            $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);

            $this->assertSame([], $this->sweep($user, self::NEVER_EXTERNAL), $role->value);
        }
    }
}
