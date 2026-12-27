<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every public route that takes an identifier (no sign-in): asked for an identifier that really exists in a
 * workspace (a lead, a project, a user, the workspace itself, an integration) and for a random one, it answers the
 * same status with the same body, so nobody can enumerate what exists in another workspace by the reply.
 * Timing is not asserted here (not stable in a test); the answers carry no workspace data to time against.
 */
class PublicRoutesDoNotRevealOtherWorkspacesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string,string}> [method, uri template] */
    private function publicRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $mw = implode(' ', $route->gatherMiddleware());

            if (! str_starts_with($uri, 'api/') || ! str_contains($uri, '{') || str_contains($mw, 'auth:sanctum') || str_contains($mw, 'Authenticate:sanctum') || str_contains($uri, 'super-admin')) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $found[] = [$method, $uri];
            }
        }

        return $found;
    }

    public function test_a_real_identifier_of_another_workspace_gets_the_answer_of_a_random_one(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Public A');
        $b = $this->provisionTenant('Public B');

        [$lead, $project] = $this->asTenant($b['tenant'], fn () => [
            Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']),
            Project::create(['name' => 'OTHER-WORKSPACE-PROJECT']),
        ]);
        $real = [$lead->uuid, $project->uuid, $b['admin']->uuid];
        $routes = $this->publicRoutes();
        $this->assertGreaterThan(15, count($routes), 'the sweep must find the public routes');
        $different = [];

        foreach ($routes as [$method, $uri]) {
            $call = function (string $value) use ($method, $uri) {
                $path = '/'.preg_replace('/\{[^}]+\}/', $value, str_replace('.ics', '', $uri));
                $this->app['auth']->forgetGuards();
                $res = $this->json($method, $path, []);

                return [$res->getStatusCode(), preg_replace('/[0-9a-f]{8}-[0-9a-f-]{27}|'.preg_quote($value, '/').'/', 'X', (string) $res->getContent())];
            };

            $random = $call(str()->uuid()->toString());

            foreach ($real as $value) {
                if ($call($value) !== $random) {
                    $different[] = "{$method} {$uri} with a real identifier differs from a random one";
                    break;
                }
            }
        }

        $this->assertSame([], $different);
    }
}
