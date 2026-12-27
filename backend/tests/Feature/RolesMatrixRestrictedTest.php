<?php

namespace Tests\Feature;

use App\Models\AccessRole;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * GET /roles keeps role names and descriptions open to every role, but the detailed permission table is only for
 * someone who may see users. Nine roles, and a second workspace whose custom role never appears in the first.
 */
class RolesMatrixRestrictedTest extends TestCase
{
    use RefreshDatabase;

    private const SEES_TABLE = ['admin' => true, 'manager' => true, 'marketing_manager' => false, 'sales_manager' => true,
        'project_manager' => false, 'finance' => false, 'sales' => false, 'client_viewer' => false, 'broker_viewer' => false];

    public function test_the_permission_table_is_for_those_who_may_see_users(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $t = $this->provisionTenant('Roles A');
        $this->provisionTenant('Roles B');
        $actual = [];

        foreach (array_keys(self::SEES_TABLE) as $role) {
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);
            $this->app['auth']->forgetGuards();
            $res = $this->actingAs($user)->getJson('/api/v1/roles');

            // Roles that do not see all leads are refused outright by the users policy (the external windows, sales).
            if ($res->getStatusCode() === 403) {
                $actual[$role] = false;

                continue;
            }

            $res->assertOk();
            $roles = $res->json('data.roles');
            $this->assertNotEmpty($roles[0]['label'], "{$role} still gets the role names");
            $detailed = count(array_filter($roles, fn ($r) => ! empty($r['grants']))) > 0;
            $actual[$role] = $detailed && ! empty($res->json('data.resources'));
        }

        $this->assertSame(self::SEES_TABLE, $actual);
    }

    public function test_a_custom_role_of_another_workspace_never_appears(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Roles Owner');
        $b = $this->provisionTenant('Roles Other');
        app(TenantContext::class)->withTenant($b['tenant'], fn () => AccessRole::create(['key' => 'secret_role', 'name' => 'Hidden Role', 'base_role' => 'sales', 'grants' => ['leads' => ['view']]]));
        $adminA = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => 'admin']);
        $salesA = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => 'sales']);

        foreach ([$adminA, $salesA] as $user) {
            $this->app['auth']->forgetGuards();
            $this->assertStringNotContainsString('Hidden Role', $this->actingAs($user)->getJson('/api/v1/roles')->getContent());
        }
    }
}
