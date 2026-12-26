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
 * A role built in the matrix on /access, asked to WRITE at every real route that has no parameters.
 * A role that may only view leads (or only view analytics) never gets a 2xx or a server error from a write route
 * outside its grant, in either of two workspaces. A refused write is 401, 403, 404, or 422 only where validation
 * runs before the gate, which would still not have written anything.
 */
class CustomRoleWriteSweepTest extends TestCase
{
    use RefreshDatabase;

    private function holder(array $t, string $base, array $grants): User
    {
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/access/roles', ['name' => 'مخصص '.str()->random(4), 'base_role' => $base, 'grants' => $grants])->assertCreated()->json('data.role.id');
        $user = $this->makeUser($t['tenant'], Role::Sales);
        $this->actingAs($t['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $id])->assertOk();
        $this->app['auth']->forgetGuards();

        return $user->fresh();
    }

    /** @return list<array{string,string,string}> [method, uri, area] */
    private function writeRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/') || str_contains($uri, '{') || ! str_contains(implode(' ', $route->gatherMiddleware()), 'auth:sanctum')) {
                continue;
            }

            foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $area = RoutePermission::for(Request::create('/'.$uri, $method));

                if ($area !== null && $area !== '') {
                    $found[] = [$method, '/'.$uri, $area];
                }
            }
        }

        return $found;
    }

    private function leaks(User $user, array $grants): array
    {
        $given = collect($grants)->flatMap(fn ($actions, $resource) => array_map(fn ($a) => "$resource.$a", $actions))->all();
        $leaks = [];

        foreach ($this->writeRoutes() as [$method, $uri, $area]) {
            $request = Request::create($uri, $method);
            $request->setUserResolver(fn () => $user);

            // A role that may only view is refused a write even in its own area; the area name only decides the read side.
            if (RoutePermission::alsoGrantedBy($request) !== [] && in_array($area, $given, true)) {
                continue;
            }

            $status = $this->actingAs($user)->json($method, $uri)->getStatusCode();
            $this->app['auth']->forgetGuards();

            if (($status >= 200 && $status < 300) || $status >= 500) {
                $leaks[] = "$method $uri ($area) -> $status";
            }
        }

        return $leaks;
    }

    public function test_a_view_only_leads_role_writes_nothing_in_either_workspace(): void
    {
        $a = $this->provisionTenant('Write A');
        $b = $this->provisionTenant('Write B');
        $grants = ['leads' => ['view']];

        $this->assertNotEmpty($this->writeRoutes());

        foreach ([$a, $b] as $workspace) {
            $this->assertSame([], $this->leaks($this->holder($workspace, 'sales', $grants), $grants));
        }
    }

    public function test_a_view_only_analytics_role_writes_nothing(): void
    {
        $a = $this->provisionTenant('Write C');
        $grants = ['analytics' => ['view']];

        $this->assertSame([], $this->leaks($this->holder($a, 'marketing_manager', $grants), $grants));
    }
}
