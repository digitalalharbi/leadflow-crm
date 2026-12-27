<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Support\ProjectContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * Two surfaces of the owner's list, each with a second workspace next to the first.
 *
 * Exports: a role built in the matrix, limited to one project and without the contact right, exports a lead file and a
 * report file that carry only its project, with no phone or e-mail, and nothing of the other workspace.
 * Settings writes: changing qualification rules, workspace settings, security, users, roles and API keys is the
 * administrator's alone; every other role of the workspace is refused.
 */
class ExportScopeAndSettingsWritesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_scoped_role_without_contacts_exports_only_its_project_and_no_numbers(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Export Scope A');
        $b = $this->provisionTenant('Export Scope B');

        [$p1] = $this->asTenant($a['tenant'], function () {
            $p1 = Project::create(['name' => 'IN-SCOPE-PROJECT']);
            $p2 = Project::create(['name' => 'OUT-OF-SCOPE-PROJECT']);
            Lead::create(['full_name' => 'In Scope Lead', 'phone' => '0551110001', 'phone_normalized' => '+966551110001', 'email' => 'in.scope@example.test', 'status' => 'new', 'project_id' => $p1->id]);
            Lead::create(['full_name' => 'OUT-OF-SCOPE-LEAD', 'phone' => '0559990001', 'phone_normalized' => '+966559990001', 'email' => 'out.scope@example.test', 'status' => 'new', 'project_id' => $p2->id]);

            return [$p1, $p2];
        });
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));

        $roleId = $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', [
            'name' => 'مخصص '.str()->random(4), 'base_role' => 'manager', 'project_scoped' => true,
            'grants' => ['leads' => ['view', 'export'], 'projects' => ['view'], 'analytics' => ['view', 'export'], 'dashboard' => ['view']],
        ])->assertCreated()->json('data.role.id');
        $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $roleId])->assertOk();
        $user->projects()->attach($p1->id);

        $files = [];
        foreach (['/api/v1/leads/export', '/api/v1/reports/export?type=project'] as $path) {
            $this->app['auth']->forgetGuards();
            $res = $this->actingAs($user->fresh())->get($path)->assertOk();
            // The test kernel runs `terminate` (which clears the project scope) before a streamed body is read, while a real
            // request streams first. Put the scope back to the state of a stream in flight, exactly as the middleware set it.
            app(ProjectContext::class)->restrictTo([$p1->id]);
            $files[$path] = $res->streamedContent();
        }

        $this->assertStringContainsString('In Scope Lead', $files['/api/v1/leads/export'], 'the file really carries the role\'s own project');
        $this->assertStringContainsString('IN-SCOPE-PROJECT', $files['/api/v1/reports/export?type=project']);

        foreach ($files as $path => $csv) {
            foreach (['OUT-OF-SCOPE', '559990001', 'out.scope', 'OTHER-WORKSPACE', '551110001', 'in.scope'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $csv, "{$path}: {$forbidden}");
            }
        }
    }

    public function test_changing_settings_security_users_roles_and_keys_is_the_administrators_alone(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $t = $this->provisionTenant('Settings Writes A');
        $this->provisionTenant('Settings Writes B');
        $calls = [
            ['PATCH', '/api/v1/settings/qualification-rules'], ['POST', '/api/v1/settings/qualification-rules/run'], ['PATCH', '/api/v1/settings'],
            ['PATCH', '/api/v1/settings/security'], ['POST', '/api/v1/users'], ['POST', '/api/v1/access/roles'], ['POST', '/api/v1/api-keys'],
        ];

        foreach (Role::tenantRoles() as $role) {
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);

            foreach ($calls as [$method, $path]) {
                $this->app['auth']->forgetGuards();
                $status = $this->actingAs($user)->json($method, $path, [])->getStatusCode();

                if ($role === 'admin') {
                    $this->assertNotContains($status, [403, 404], "admin {$method} {$path}");
                } else {
                    $this->assertSame(403, $status, "{$role} {$method} {$path}");
                }
            }
        }
    }
}
