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
 * A role built in the matrix on /access, asked at every real route.
 * It reads exactly what it was granted (and what the route gate lists as also granted by it) and nothing else:
 * every other parameterless GET route answers 401, 403 or 404, never 200 and never a server error. Swept in two
 * workspaces so the grant of one never opens the other.
 */
class CustomRoleSweepTest extends TestCase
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

    /** @return list<array{string,string}> */
    private function readRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/') || ! in_array('GET', $route->methods(), true) || str_contains($uri, '{')) {
                continue;
            }

            if (! str_contains(implode(' ', $route->gatherMiddleware()), 'auth:sanctum')) {
                continue;
            }

            $area = RoutePermission::for(Request::create('/'.$uri, 'GET'));

            if ($area !== null && $area !== '') {
                $found[] = ['/'.$uri, $area];
            }
        }

        return $found;
    }

    /** What a holder of these grants may not read, but gets: the route, the area it asks for and the status. */
    private function leaks(User $user, array $grants): array
    {
        $given = collect($grants)->flatMap(fn ($actions, $resource) => array_map(fn ($a) => "$resource.$a", $actions))->all();
        $leaks = [];

        foreach ($this->readRoutes() as [$uri, $area]) {
            $request = Request::create($uri, 'GET');
            $request->setUserResolver(fn () => $user);

            if (in_array($area, $given, true) || RoutePermission::alsoGrantedBy($request) !== []) {
                continue;
            }

            $status = $this->actingAs($user)->getJson($uri)->getStatusCode();
            $this->app['auth']->forgetGuards();

            if ($status === 200 || $status >= 500) {
                $leaks[] = "$uri ($area) -> $status";
            }
        }

        return $leaks;
    }

    public function test_a_role_that_may_only_view_leads_reads_nothing_else_in_either_workspace(): void
    {
        $a = $this->provisionTenant('Custom A');
        $b = $this->provisionTenant('Custom B');
        $grants = ['leads' => ['view']];

        $this->assertNotEmpty($this->readRoutes());

        foreach ([$a, $b] as $workspace) {
            $this->assertSame([], $this->leaks($this->holder($workspace, 'sales', $grants), $grants));
        }
    }

    public function test_a_role_that_may_only_view_analytics_reads_nothing_else(): void
    {
        $a = $this->provisionTenant('Custom C');
        $grants = ['analytics' => ['view']];

        $this->assertSame([], $this->leaks($this->holder($a, 'marketing_manager', $grants), $grants));
    }
}
