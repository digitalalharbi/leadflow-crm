<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The background export (`POST /exports`) is open to every signed-in person at the gate because each export checks its own
 * right, and it must check the same right as the direct download (`GET /leads/export`): whoever the server refuses on one
 * path is refused on the other. Found open: a manager whose workspace took away `leads.export` (or `leads.view`) was still
 * given the whole lead file by the background route. Two workspaces: a rule on a person of one never touches the other.
 */
class BackgroundExportHonoursTakenRightsTest extends TestCase
{
    use RefreshDatabase;

    private function code(User $user, string $method, string $url, array $body = []): int
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->json($method, $url, $body)->getStatusCode();
    }

    public function test_every_role_gets_the_background_lead_export_exactly_when_it_gets_the_direct_one(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Export Same A');
        $this->provisionTenant('Export Same B');

        foreach (Role::tenantRoles() as $role) {
            $user = $role === 'admin' ? $a['admin'] : User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);
            $direct = $this->code($user, 'GET', '/api/v1/leads/export') === 200;
            $background = $this->code($user, 'POST', '/api/v1/exports', ['kind' => 'leads', 'format' => 'csv']);

            $this->assertSame($direct ? 201 : 403, $background, "{$role}: the background export follows the direct one");
        }
    }

    public function test_a_right_taken_from_a_person_is_taken_from_both_paths_and_only_in_their_workspace(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Export Taken A');
        $b = $this->provisionTenant('Export Taken B');
        $managerA = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $managerB = User::factory()->create(['tenant_id' => $b['tenant']->id, 'role' => Role::Manager]);
        $other = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);

        $ask = fn (User $u) => $this->code($u, 'POST', '/api/v1/exports', ['kind' => 'leads', 'format' => 'csv']);
        $this->assertSame(201, $ask($managerA));

        foreach (['leads.export', 'leads.view'] as $right) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($a['admin'])->putJson('/api/v1/access/rules', ['layer' => 'user', 'user_id' => $managerA->uuid, 'rules' => [['permission' => $right, 'effect' => 'deny']]])->assertOk();

            $this->assertSame(403, $this->code($managerA, 'GET', '/api/v1/leads/export'), "{$right}: direct");
            $this->assertSame(403, $ask($managerA), "{$right}: background");
            $this->assertSame(201, $ask($other), "{$right}: a colleague with the same role keeps it");
            $this->assertSame(201, $ask($managerB), "{$right}: the other workspace is not touched");
        }

        // Giving it back opens it again.
        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->putJson('/api/v1/access/rules', ['layer' => 'user', 'user_id' => $managerA->uuid, 'rules' => []])->assertOk();
        $this->assertSame(201, $ask($managerA));
    }
}
