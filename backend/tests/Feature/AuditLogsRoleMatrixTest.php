<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * Who may read the audit trail screen (`GET /api/v1/audit`), with a second workspace beside the first.
 *
 * Only the administrator and the manager read it. Every other role of the workspace is refused by the server, and so is a
 * role built in the matrix without the audit right, or limited to some projects. The trail carries a role change and
 * an API key's creation for the people allowed in, and never an entry of the other workspace.
 */
class AuditLogsRoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_administrator_and_the_manager_read_the_trail(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Audit Matrix A');
        $this->provisionTenant('Audit Matrix B');

        foreach (Role::tenantRoles() as $role) {
            $user = $role === 'admin' ? $a['admin'] : User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
            $this->app['auth']->forgetGuards();
            $status = $this->actingAs($user)->getJson('/api/v1/audit')->getStatusCode();

            if (in_array($role, ['admin', 'manager'], true)) {
                $this->assertSame(200, $status, "{$role} reads the trail");
            } else {
                $this->assertSame(403, $status, "{$role} is refused by the server");
            }
        }
    }

    public function test_a_matrix_role_reads_the_trail_only_with_the_audit_right_and_not_when_limited_to_projects(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Audit Matrix Custom A');

        $make = function (array $grants, bool $scoped) use ($a): User {
            $this->app['auth']->forgetGuards();
            $roleId = $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', [
                'name' => 'مخصص '.str()->random(4), 'base_role' => 'manager', 'project_scoped' => $scoped, 'grants' => $grants,
            ])->assertCreated()->json('data.role.id');
            $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
            $this->app['auth']->forgetGuards();
            $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $roleId])->assertOk();

            return $user->fresh();
        };

        $without = $make(['dashboard' => ['view']], false);
        $with = $make(['audit' => ['view'], 'dashboard' => ['view']], false);
        $limited = $make(['audit' => ['view'], 'dashboard' => ['view']], true);

        $this->app['auth']->forgetGuards();
        $this->actingAs($without)->getJson('/api/v1/audit')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($with)->getJson('/api/v1/audit')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($limited)->getJson('/api/v1/audit')->assertForbidden();
    }

    public function test_the_trail_shows_a_role_and_key_change_to_the_administrator_and_nothing_of_another_workspace(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Audit Matrix Entries A');
        $b = $this->provisionTenant('Audit Matrix Entries B');

        $this->app['auth']->forgetGuards();
        $this->actingAs($b['admin'])->postJson('/api/v1/api-keys', ['name' => 'OTHER-WORKSPACE-KEY', 'scopes' => ['leads:read']])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->postJson('/api/v1/api-keys', ['name' => 'OWN-KEY', 'scopes' => ['leads:read']])->assertCreated();
        $person = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$person->uuid}", ['role' => 'manager'])->assertOk();

        $this->app['auth']->forgetGuards();
        $body = $this->actingAs($a['admin'])->getJson('/api/v1/audit?days=30&limit=300')->assertOk()->getContent();

        $this->assertStringContainsString('api_key.created', $body);
        $this->assertStringContainsString('user.role_changed', $body);
        $this->assertStringNotContainsString('OTHER-WORKSPACE', $body);

        // The sales person whose role was changed is not let in by having been the subject of an entry.
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]))->getJson('/api/v1/audit')->assertForbidden();
    }
}
