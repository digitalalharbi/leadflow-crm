<?php

namespace Tests\Feature;

use App\Domain\Access\WorkspaceModules;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Taking one module from one person closes every route of that module for that person, and for nobody else.
 * Asked at every real parameterless GET route the module owns: the person is refused after, a colleague of the same role
 * in the same workspace and a manager of another workspace answer exactly what they answered before.
 */
class OneModuleOffForOnePersonTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> uris (with a leading slash) owned by the module */
    private function routesOf(array $module): array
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

            $path = substr($uri, 7);

            foreach ($module['paths'] as $prefix) {
                if (! str_contains($prefix, '*') && ($path === $prefix || str_starts_with($path, $prefix.'/'))) {
                    $found[] = '/'.$uri;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** @param list<string> $uris */
    private function statuses(User $user, array $uris): array
    {
        $out = [];

        foreach ($uris as $uri) {
            $this->app['auth']->forgetGuards();
            $out[$uri] = $this->actingAs($user)->getJson($uri)->getStatusCode();
        }

        return $out;
    }

    public function test_every_personal_module_closes_all_its_routes_for_that_person_only(): void
    {
        // Many requests in a row: the rate limiter would answer 429 before the permission gate is reached.
        $this->withoutMiddleware(ThrottleRequests::class);

        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Module A');
        $b = $this->provisionTenant('Module B');
        $person = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $colleague = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $other = User::factory()->create(['tenant_id' => $b['tenant']->id, 'role' => Role::Manager]);

        $checked = 0;

        foreach (WorkspaceModules::personal() as $key => $module) {
            $uris = $this->routesOf($module);

            if ($uris === []) {
                continue;
            }

            $before = $this->statuses($person, $uris);
            $colleagueBefore = $this->statuses($colleague, $uris);
            $otherBefore = $this->statuses($other, $uris);

            $this->app['auth']->forgetGuards();
            $this->actingAs($owner)->patchJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}/users/{$person->uuid}/access", ['module' => $key, 'allowed' => false])->assertOk();

            $after = $this->statuses($person, $uris);

            foreach ($uris as $uri) {
                if ($before[$uri] >= 200 && $before[$uri] < 300) {
                    $this->assertContains($after[$uri], [403, 404], "$key: $uri stayed open for the person ({$after[$uri]})");
                    $checked++;
                }
            }

            $this->assertSame($colleagueBefore, $this->statuses($colleague, $uris), "$key: a colleague changed");
            $this->assertSame($otherBefore, $this->statuses($other, $uris), "$key: another workspace changed");

            // Put it back so the next module is asked of the same person.
            $this->app['auth']->forgetGuards();
            $this->actingAs($owner)->patchJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}/users/{$person->uuid}/access", ['module' => $key, 'allowed' => true])->assertOk();
        }

        $this->assertGreaterThan(10, $checked, 'the sweep asked too few open routes to mean anything');
    }
}
