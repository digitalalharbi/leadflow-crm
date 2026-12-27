<?php

namespace Tests\Feature;

/**
 * Every GET route of the workspace (those without a parameter, and those with a parameter asked for a lead and for a
 * project the person was NOT given), read by each limited role: project manager, client and broker windows, managers
 * limited to one project, and a sales rep with one assigned lead. A lead of another project (assigned to someone
 * else), its contact details and its campaign, and a lead of a second workspace, never appear in any answer.
 * (A rep's "unassigned" queue on my day is by design; the out-of-scope lead here is assigned to another rep.)
 */
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ScopeSweepAllReadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_read_returns_a_lead_or_project_outside_the_person_s_scope(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('A');
        $b = $this->provisionTenant('B');
        $out = [];
        [$p1,$p2,$sales,$lin,$lout] = $this->asTenant($a['tenant'], function () use ($a) {
            $p1 = Project::create(['name' => 'IN-SCOPE-PROJECT']);
            $p2 = Project::create(['name' => 'OUT-OF-SCOPE-PROJECT']);
            $sales = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);
            $lin = Lead::create(['full_name' => 'In Scope Lead', 'phone' => '0551110001', 'phone_normalized' => '+966551110001', 'status' => 'new', 'project_id' => $p1->id, 'assigned_to' => $sales->id]);
            $lout = Lead::create(['full_name' => 'OUT-OF-SCOPE-LEAD', 'phone' => '0559990001', 'phone_normalized' => '+966559990001', 'email' => 'out.scope@example.test', 'status' => 'new', 'project_id' => $p2->id, 'campaign_name' => 'OUT-CAMPAIGN', 'assigned_to' => User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales])->id]);

            return [$p1, $p2, $sales, $lin, $lout];
        });
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));
        $mk = function ($role, $limited) use ($a, $p1) {
            $u = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
            if ($limited) {
                $u->forceFill(['all_projects' => false])->save();
            } $u->projects()->attach($p1->id);

            return $u->fresh();
        };
        // A role built in the matrix and marked "only the projects given": same server rule as the built-in scoped roles.
        $roleId = $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', ['name' => 'مخصص '.str()->random(4), 'base_role' => 'manager', 'project_scoped' => true, 'grants' => ['leads' => ['view', 'export'], 'dashboard' => ['view'], 'projects' => ['view'], 'analytics' => ['view'], 'campaigns' => ['view']]])->assertCreated()->json('data.role.id');
        $custom = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$custom->uuid}", ['access_role_id' => $roleId])->assertOk();
        $custom->projects()->attach($p1->id);
        $this->app['auth']->forgetGuards();
        $users = ['custom(project scoped)' => $custom->fresh(), 'project_manager' => $mk('project_manager', false), 'client_viewer' => $mk('client_viewer', false), 'broker_viewer' => $mk('broker_viewer', false), 'manager(limited)' => $mk('manager', true), 'marketing_manager(limited)' => $mk('marketing_manager', true), 'sales_manager(limited)' => $mk('sales_manager', true), 'sales' => $sales];
        $this->app['auth']->forgetGuards();
        $own = $this->actingAs($users['custom(project scoped)'])->getJson('/api/v1/leads')->assertOk()->getContent();
        $this->assertStringContainsString('In Scope Lead', $own, 'the custom scoped role really reads its own project');
        $this->assertStringNotContainsString('OUT-OF-SCOPE-LEAD', $own);
        $markers = ['OUT-OF-SCOPE-LEAD', '559990001', 'out.scope', 'OUT-CAMPAIGN', 'OTHER-WORKSPACE'];
        $routes = [];
        foreach (Route::getRoutes() as $r) {
            $u = $r->uri();
            if (! str_starts_with($u, 'api/v1/') || ! in_array('GET', $r->methods()) || ! str_contains(implode(' ', $r->gatherMiddleware()), 'auth:sanctum') || preg_match('#super-admin|platform|/export#', $u)) {
                continue;
            }
            if (! str_contains($u, '{')) {
                $routes[] = ['/'.$u];
            } else {
                $routes[] = ['/'.preg_replace('/\{[^}]+\}/', $lout->uuid, $u)];
                $routes[] = ['/'.preg_replace('/\{[^}]+\}/', $p2->uuid, $u)];
            }
        }
        $n = 0;
        foreach ($users as $label => $u) {
            foreach ($routes as [$p]) {
                $this->app['auth']->forgetGuards();
                $res = $this->actingAs($u)->getJson($p);
                $n++;
                if ($res->getStatusCode() !== 200) {
                    continue;
                } $c = $res->getContent();
                foreach ($markers as $m) {
                    if (str_contains($c, $m)) {
                        $out[] = "$label $p ($m)";
                        break;
                    }
                }
            }
        }
        $this->assertGreaterThan(1500, $n, 'the sweep must really read the routes');
        $this->assertSame([], array_values(array_unique($out)));
    }
}
