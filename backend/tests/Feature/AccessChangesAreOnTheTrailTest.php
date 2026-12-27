<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every change of who may do what leaves an entry in the workspace's own audit trail: who did it, to what, what it was
 * before and what it is now, and never a secret. Two workspaces act side by side; each trail holds only its own entries,
 * and only the administrator and the manager can read it.
 */
class AccessChangesAreOnTheTrailTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Sup3r-Secret-Pass-9';

    /** @return array<string,mixed> */
    private function entry(int $tenantId, string $action): array
    {
        $row = DB::table('audit_logs')->where('tenant_id', $tenantId)->where('action', $action)->orderByDesc('id')->first();
        $this->assertNotNull($row, "{$action} was written");

        return ['row' => $row, 'changes' => json_decode((string) $row->changes, true) ?: []];
    }

    public function test_every_access_change_writes_an_entry_with_actor_target_before_and_after_and_no_secret(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Trail A');
        $b = $this->provisionTenant('Trail B');
        $admin = $a['admin'];
        $act = function (User $who, string $method, string $url, array $body = []) {
            $this->app['auth']->forgetGuards();

            return $this->actingAs($who)->json($method, $url, $body);
        };

        // The other workspace does the same kinds of things, so a mix-up would show.
        $act($b['admin'], 'POST', '/api/v1/api-keys', ['name' => 'OTHER-WORKSPACE-KEY', 'scopes' => ['leads:read']])->assertCreated();
        $act($b['admin'], 'POST', '/api/v1/access/roles', ['name' => 'OTHER-WORKSPACE-ROLE', 'base_role' => 'manager', 'grants' => ['dashboard' => ['view']]])->assertCreated();

        // People and roles.
        $person = $act($admin, 'POST', '/api/v1/users', ['name' => 'Trail Person', 'email' => 'trail.person@example.test', 'role' => 'sales', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $personId = $person->json('data.user.id');
        $this->assertNotNull($personId, 'the person was created: '.$person->getContent());
        $custom = $act($admin, 'POST', '/api/v1/access/roles', ['name' => 'مدقق', 'base_role' => 'manager', 'grants' => ['dashboard' => ['view']]])->assertCreated();
        $customId = $custom->json('data.role.id');
        $customKey = $custom->json('data.role.key');
        $act($admin, 'PATCH', "/api/v1/users/{$personId}", ['role' => 'manager'])->assertOk();
        $act($admin, 'PATCH', "/api/v1/users/{$personId}", ['access_role_id' => $customId])->assertOk();
        $act($admin, 'PATCH', "/api/v1/access/roles/{$customKey}", ['grants' => ['dashboard' => ['view'], 'leads' => ['view']]])->assertOk();
        $act($admin, 'PATCH', '/api/v1/access/roles/finance', ['grants' => ['dashboard' => ['view']]])->assertOk();
        $act($admin, 'PUT', '/api/v1/access/rules', ['layer' => 'user', 'user_id' => $personId, 'rules' => [['permission' => 'leads.export', 'effect' => 'deny']]])->assertOk();
        $act($admin, 'PATCH', "/api/v1/users/{$personId}", ['role' => 'sales'])->assertOk();

        // Keys.
        $key = $act($admin, 'POST', '/api/v1/api-keys', ['name' => 'trail-key', 'scopes' => ['leads:read']])->assertCreated();
        $plain = (string) $key->json('data.plain');
        $this->assertNotSame('', $plain);
        $keyId = $key->json('data.key.id');
        $rotated = $act($admin, 'POST', "/api/v1/api-keys/{$keyId}/rotate")->assertCreated();
        $plain2 = (string) $rotated->json('data.plain');
        $act($admin, 'DELETE', '/api/v1/api-keys/'.$rotated->json('data.key.id'))->assertOk();

        // Links.
        $share = $act($admin, 'POST', '/api/v1/report-shares', ['name' => 'trail-link', 'preset' => 'marketing', 'password' => self::PASSWORD])->assertCreated()->json('data.share');
        $token = basename($share['url']);
        $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/pause")->assertOk();
        $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/regenerate")->assertOk();
        $act($admin, 'POST', "/api/v1/report-shares/{$share['id']}/revoke")->assertOk();

        // A team, and a person taken out of it, and then out of the workspace.
        $team = $act($admin, 'POST', '/api/v1/sales/teams', ['name' => 'Trail Team', 'members' => [$personId]])->assertCreated()->json('data');
        $teamId = $team['id'] ?? $team['uuid'] ?? $team['team']['id'] ?? null;
        $this->assertNotNull($teamId, 'team response: '.json_encode($team));
        $act($admin, 'PUT', "/api/v1/sales/teams/{$teamId}", ['name' => 'Trail Team', 'members' => []])->assertOk();
        $act($admin, 'DELETE', "/api/v1/users/{$personId}")->assertOk();

        $tenant = $a['tenant']->id;

        // action => [needs a target, needs before, needs after]
        $required = [
            'user.created' => [true, false, true],
            'access.role_created' => [true, false, true],
            'user.role_changed' => [true, true, true],
            'access.role_updated' => [false, true, true],
            'access.rules_changed' => [false, true, true],
            'api_key.created' => [true, false, true],
            'api_key.rotated' => [true, true, true],
            'api_key.revoked' => [true, true, true],
            'report_share.created' => [true, false, true],
            'report_share.paused' => [true, true, true],
            'report_share.regenerated' => [true, true, true],
            'report_share.revoked' => [true, true, true],
            'sales_team.created' => [true, false, true],
            'sales_team.updated' => [true, true, true],
            'user.deleted' => [true, true, true],
        ];

        foreach ($required as $action => [$target, $before, $after]) {
            ['row' => $row, 'changes' => $changes] = $this->entry($tenant, $action);
            $this->assertSame($admin->id, (int) $row->user_id, "{$action}: who did it");

            if ($target) {
                $this->assertNotNull($row->auditable_id, "{$action}: what it was done to");
            }

            $before && $this->assertArrayHasKey('before', $changes, "{$action}: before");
            $after && $this->assertArrayHasKey('after', $changes, "{$action}: after");

            if ($before && $after) {
                $this->assertNotSame($changes['before'], $changes['after'], "{$action}: before and after differ");
            }
        }

        // Role change goes from the role it had to the role it has, in both steps.
        $steps = DB::table('audit_logs')->where('tenant_id', $tenant)->where('action', 'user.role_changed')->orderBy('id')->get()->map(fn ($r) => json_decode((string) $r->changes, true));
        $this->assertCount(3, $steps);
        $this->assertSame('sales', $steps[0]['before']['role']);
        $this->assertSame('manager', $steps[0]['after']['role']);
        $this->assertNull($steps[0]['before']['access_role_id']);
        $this->assertNotNull($steps[1]['after']['access_role_id']);
        $this->assertSame($steps[1]['after']['access_role_id'], $steps[2]['before']['access_role_id']);

        // A person leaving a team is a before with them and an after without.
        $left = $this->entry($tenant, 'sales_team.updated')['changes'];
        $this->assertSame([$personId], $left['before']['members']);
        $this->assertSame([], $left['after']['members']);

        // No secret anywhere in the workspace's trail: not the keys, not the password, not the link's token or its hash.
        $everything = DB::table('audit_logs')->where('tenant_id', $tenant)->get()->map(fn ($r) => $r->changes.'|'.$r->user_agent)->implode("\n");

        foreach ([$plain, $plain2, self::PASSWORD, $token] as $secret) {
            $this->assertNotSame('', $secret);
            $this->assertStringNotContainsString($secret, $everything);
        }
        $this->assertStringNotContainsString('$2y$', $everything, 'no password hash');

        // Nothing of the other workspace, in the table or on the screen.
        $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $tenant)->where('changes', 'like', '%OTHER-WORKSPACE%')->count());
        $this->assertGreaterThan(0, DB::table('audit_logs')->where('tenant_id', $b['tenant']->id)->where('action', 'api_key.created')->count());

        $screen = $act($admin, 'GET', '/api/v1/audit?days=30&limit=300')->assertOk()->getContent();
        $this->assertStringContainsString('api_key.created', $screen);
        $this->assertStringNotContainsString('OTHER-WORKSPACE', $screen);

        // Who may read it: the administrator and the manager; no one else, whatever they did to be on it.
        $manager = User::factory()->create(['tenant_id' => $tenant, 'role' => Role::Manager]);
        $act($manager, 'GET', '/api/v1/audit')->assertOk();

        foreach (['sales', 'marketing_manager', 'sales_manager', 'project_manager', 'finance', 'client_viewer', 'broker_viewer'] as $role) {
            $act(User::factory()->create(['tenant_id' => $tenant, 'role' => $role]), 'GET', '/api/v1/audit')->assertForbidden();
        }
    }
}
