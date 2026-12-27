<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Support\ProjectContext;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * A streamed lead export, run the way a real request runs: the kernel handles the request, the body is streamed to the
 * client, and only then does `terminate` clear the person's project scope. (The test client reads the body after
 * `terminate`, so it cannot show this order; this drives the kernel by hand.) A project-scoped role gets its project's
 * rows only, no contact details when it has no contact right, and nothing of a second workspace.
 */
class StreamedExportKeepsProjectScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_stream_is_read_while_the_scope_is_still_set_and_carries_only_the_project(): void
    {
        $a = $this->provisionTenant('Stream A');
        $b = $this->provisionTenant('Stream B');

        $p1 = $this->asTenant($a['tenant'], function () {
            $p1 = Project::create(['name' => 'IN-SCOPE-PROJECT']);
            $p2 = Project::create(['name' => 'OUT-OF-SCOPE-PROJECT']);
            Lead::create(['full_name' => 'In Scope Lead', 'phone' => '0551110001', 'phone_normalized' => '+966551110001', 'email' => 'in.scope@example.test', 'status' => 'new', 'project_id' => $p1->id]);
            Lead::create(['full_name' => 'OUT-OF-SCOPE-LEAD', 'phone' => '0559990001', 'phone_normalized' => '+966559990001', 'status' => 'new', 'project_id' => $p2->id]);

            return $p1;
        });
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));

        $roleId = $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', [
            'name' => 'مخصص '.str()->random(4), 'base_role' => 'manager', 'project_scoped' => true,
            'grants' => ['leads' => ['view', 'export'], 'projects' => ['view'], 'dashboard' => ['view']],
        ])->assertCreated()->json('data.role.id');
        $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $roleId])->assertOk();
        $user->projects()->attach($p1->id);
        $token = $user->fresh()->createToken('stream-test')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $kernel = $this->app->make(Kernel::class);
        $request = Request::create('/api/v1/leads/export', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'text/csv']);
        $response = $kernel->handle($request);

        $this->assertSame(200, $response->getStatusCode());

        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $kernel->terminate($request, $response);

        $this->assertNull($this->app->make(ProjectContext::class)->ids(), 'terminate clears the scope once the response has gone');
        $this->assertStringContainsString('In Scope Lead', $csv);

        foreach (['OUT-OF-SCOPE', '559990001', 'OTHER-WORKSPACE', '551110001', 'in.scope'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $csv, $forbidden);
        }
    }
}
