<?php

namespace Tests\Feature;

use App\Domain\Access\Permissions;
use App\Domain\Access\RoutePermission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The screen hides a settings tab, an export or a share-link control from a role; the server must refuse the same
 * thing. Every route of the settings, export and report-sharing areas that has no parameter is called by each built-in
 * role and by roles built in the matrix, in one workspace while another exists. Wherever the role's own permission
 * table does not hold what the route asks for, the answer must be a refusal (never 2xx, never a server error).
 */
class HiddenSettingsRefusedByServerTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string,string,string}> [method, uri, "area.action"] */
    private function routes(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/') || str_contains($uri, '{') || ! str_contains(implode(' ', $route->gatherMiddleware()), 'auth:sanctum')) {
                continue;
            }

            foreach (array_intersect($route->methods(), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $needs = RoutePermission::for(Request::create('/'.$uri, $method));

                if (is_string($needs) && $needs !== '' && (str_starts_with($needs, 'settings.') || str_starts_with($needs, 'reports_share.') || str_ends_with($needs, '.export'))) {
                    $found[] = [$method, '/'.$uri, $needs];
                }
            }
        }

        return $found;
    }

    private function leaks(User $user, array $held): array
    {
        $leaks = [];

        foreach ($this->routes() as [$method, $uri, $needs]) {
            $request = Request::create($uri, $method);
            $request->setUserResolver(fn () => $user);

            if (in_array($needs, $held, true) || array_intersect(RoutePermission::alsoGrantedBy($request), $held) !== []) {
                continue;
            }

            $this->app['auth']->forgetGuards();
            $status = $this->actingAs($user)->json($method, $uri, [])->getStatusCode();

            if ($status < 400 || $status >= 500 || $status === 422) {
                $leaks[] = "{$user->role->value} {$method} {$uri} needs {$needs} -> {$status}";
            }
        }

        return $leaks;
    }

    public function test_every_built_in_matrix_role_is_refused_what_its_table_does_not_hold(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $t = $this->provisionTenant('Hidden A');
        $this->provisionTenant('Hidden B');
        $this->assertGreaterThan(15, count($this->routes()), 'the sweep must actually find the settings, export and sharing routes');
        $leaks = [];

        foreach (array_diff(Role::tenantRoles(), ['admin', 'manager', 'sales']) as $role) {
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);
            $leaks = [...$leaks, ...$this->leaks($user, Permissions::forRole(Role::from($role)))];
        }

        $this->assertSame([], $leaks);
    }

    public function test_a_role_built_in_the_matrix_is_refused_settings_exports_and_links_it_was_not_given(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $t = $this->provisionTenant('Hidden Built A');
        $this->provisionTenant('Hidden Built B');
        $leaks = [];

        foreach ([['leads' => ['view']], ['dashboard' => ['view'], 'settings' => ['view']], ['reports_share' => ['view'], 'analytics' => ['view']]] as $grants) {
            $id = $this->actingAs($t['admin'])->postJson('/api/v1/access/roles', ['name' => 'مخصص '.str()->random(4), 'base_role' => 'sales', 'grants' => $grants])->assertCreated()->json('data.role.id');
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => Role::Sales]);
            $this->actingAs($t['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $id])->assertOk();
            $held = collect($grants)->flatMap(fn ($actions, $resource) => array_map(fn ($a) => "$resource.$a", $actions))->all();
            $leaks = [...$leaks, ...$this->leaks($user->fresh(), $held)];
        }

        $this->assertSame([], $leaks);
    }
}
