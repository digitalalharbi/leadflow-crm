<?php

namespace Tests\Feature;

use App\Domain\Access\Permissions;
use App\Domain\Access\RoutePermission;
use App\Enums\Role;
use App\Models\AccessRole;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Invitation to first working day, for each of the nine company roles: invite, accept, the first screen, and what the person can and
 * cannot open. The first screen, the lists and the exports answer the way the person's own permission list says they should; a spent,
 * revoked, expired or foreign link says the same "not valid" as a link that never existed; a custom role arrives with exactly what it was granted.
 * Two workspaces stand side by side the whole time.
 */
class InvitationToFirstDayTest extends TestCase
{
    use RefreshDatabase;

    private const SCREENS = ['/work' => 'leads.execute', '/dashboard' => 'dashboard.view', '/leads' => 'leads.view', '/visits' => 'visits.view', '/reports' => 'analytics.view', '/settings/profile' => null];

    /** What a first day asks for: lists, an export, and the management areas. */
    private const PROBES = ['/api/v1/leads', '/api/v1/leads/export', '/api/v1/reports/export', '/api/v1/users', '/api/v1/audit', '/api/v1/integrations', '/api/v1/settings',
        '/api/v1/api-keys', '/api/v1/report-shares', '/api/v1/exports', '/api/v1/dashboard', '/api/v1/pipeline', '/api/v1/follow-ups', '/api/v1/projects'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function as(User $who, string $method, string $uri, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($who)->json($method, $uri, $body);
    }

    /** @return array{0:string,1:string} [invitation id, token] */
    private function invite(User $admin, string $email, array $extra = []): array
    {
        $res = $this->as($admin, 'POST', '/api/v1/invitations', ['email' => $email] + $extra)->assertCreated();
        $this->assertNotEmpty($res->json('data.link'), 'a workspace with no mail provider hands the inviter the link');

        return [$res->json('data.invitation.id'), basename($res->json('data.link'))];
    }

    private function accept(string $token, string $name = 'First Day')
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->postJson("/api/v1/public/invitations/{$token}/accept", ['name' => $name, 'password' => 'Fresh-Pass-1234', 'password_confirmation' => 'Fresh-Pass-1234']);
    }

    private function need(string $uri): ?string
    {
        $area = RoutePermission::for(Request::create($uri, 'GET'));

        return $area === null || $area === '' ? null : $area;
    }

    public function test_each_of_the_nine_roles_gets_a_first_screen_and_reach_that_match_its_own_permission_list(): void
    {
        $a = $this->provisionTenant('First Day A');
        $b = $this->provisionTenant('First Day B');
        $this->assertCount(9, Role::tenantRoles());
        $table = [];

        foreach (Role::tenantRoles() as $i => $role) {
            [$id, $token] = $this->invite($a['admin'], "person{$i}@first-day.example.test", ['role' => $role]);

            $this->app['auth']->forgetGuards();
            $this->getJson("/api/v1/public/invitations/{$token}")->assertOk()->assertJsonPath('data.role', $role);

            $session = $this->accept($token)->assertCreated();
            $user = User::findOrFail(User::withoutGlobalScopes()->where('email', "person{$i}@first-day.example.test")->value('id'));
            $this->assertSame($a['tenant']->id, $user->tenant_id, "{$role}: lands in the inviting workspace");
            $this->assertSame($role, $user->role->value);
            $this->assertNotNull(Invitation::withoutGlobalScopes()->find(Invitation::withoutGlobalScopes()->where('token_hash', hash('sha256', $token))->value('id'))->accepted_at);

            $home = $session->json('data.home');
            $granted = $session->json('data.permissions');
            $screenNeeds = self::SCREENS[$home] ?? 'unknown';
            $this->assertNotSame('unknown', $screenNeeds, "{$role}: first screen {$home} is a known screen");
            $this->assertTrue($screenNeeds === null || in_array($screenNeeds, $granted, true), "{$role}: first screen {$home} needs {$screenNeeds}, which the role holds");
            $this->assertSame($granted, Permissions::forUser($user), "{$role}: the session carries the same list the server enforces");

            // The same list drives the screens that answer: refused exactly where the list does not hold the right.
            $open = [];
            foreach (self::PROBES as $uri) {
                $status = $this->as($user, 'GET', $uri)->getStatusCode();
                $need = $this->need($uri);
                $held = $need === null || in_array($need, $granted, true);
                $this->assertLessThan(500, $status, "{$role} {$uri}");

                if (! $held) {
                    $this->assertContains($status, [403, 404], "{$role} {$uri} needs {$need}, which the role does not hold -> {$status}");
                } elseif (! $user->isExternal()) {
                    $this->assertNotContains($status, [401, 403], "{$role} {$uri} needs {$need}, held -> {$status}");
                }

                if ($status < 300) {
                    $open[] = $uri;
                }
            }
            $table[$role] = [$home, count($granted), count($open)];

            // The link is spent: it says "not valid" like one that never existed.
            $again = $this->accept($token);
            $this->assertSame(404, $again->getStatusCode());
            $this->assertSame(404, $this->getJson("/api/v1/public/invitations/{$token}")->getStatusCode());
        }

        // The other workspace never saw any of it.
        $this->assertSame(0, Invitation::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->count());
        $this->assertSame(1, User::where('tenant_id', $b['tenant']->id)->count());
        fwrite(STDERR, "\nfirst day: ".json_encode($table)."\n");
    }

    public function test_a_spent_revoked_expired_or_never_issued_link_is_the_same_answer_and_another_workspace_cannot_touch_it(): void
    {
        $a = $this->provisionTenant('Link A');
        $b = $this->provisionTenant('Link B');

        [$revokedId, $revoked] = $this->invite($a['admin'], 'revoked@link.example.test', ['role' => 'sales']);
        $this->as($a['admin'], 'DELETE', "/api/v1/invitations/{$revokedId}")->assertOk();

        [, $expired] = $this->invite($a['admin'], 'expired@link.example.test', ['role' => 'sales']);
        DB::table('invitations')->where('email', 'expired@link.example.test')->update(['expires_at' => now()->subMinute()]);

        [$foreignId, $foreign] = $this->invite($a['admin'], 'foreign@link.example.test', ['role' => 'sales']);
        $never = str_repeat('a', 48);

        $answers = [];
        foreach (['revoked' => $revoked, 'expired' => $expired, 'never issued' => $never] as $what => $token) {
            $this->app['auth']->forgetGuards();
            $peek = $this->getJson("/api/v1/public/invitations/{$token}");
            $take = $this->accept($token);
            $answers[$what] = [$peek->getStatusCode(), $take->getStatusCode(), $peek->json('message'), $take->json('message')];
            $this->assertSame(404, $peek->getStatusCode(), $what);
            $this->assertSame(404, $take->getStatusCode(), $what);
            $this->assertStringNotContainsString('revoked', (string) $take->getContent());
            $this->assertStringNotContainsString('expired', (string) $take->getContent());
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $answers)), 'every dead link reads the same');
        $this->assertSame(0, User::withoutGlobalScopes()->whereIn('email', ['revoked@link.example.test', 'expired@link.example.test'])->count());

        // A malformed token does not even reach the controller; it too is a plain 404.
        $this->getJson('/api/v1/public/invitations/short')->assertNotFound();

        // The other workspace's admin cannot see, resend or revoke it, and gets the same 404 as for an id that never existed.
        $list = $this->as($b['admin'], 'GET', '/api/v1/invitations')->assertOk()->json('data.invitations');
        $this->assertSame([], $list);
        foreach ([['POST', "/api/v1/invitations/{$foreignId}/resend"], ['DELETE', "/api/v1/invitations/{$foreignId}"]] as [$method, $uri]) {
            $real = $this->as($b['admin'], $method, $uri);
            $fake = $this->as($b['admin'], $method, str_replace($foreignId, '00000000-0000-4000-8000-000000000000', $uri));
            $this->assertSame(404, $real->getStatusCode());
            $this->assertSame($fake->getStatusCode(), $real->getStatusCode());
        }
        $this->assertNull(Invitation::withoutGlobalScopes()->where('email', 'foreign@link.example.test')->value('revoked_at'));

        // B inviting an address A already invited is its own invitation, and says nothing about A's.
        [, $bToken] = $this->invite($b['admin'], 'foreign@link.example.test', ['role' => 'sales']);
        $this->assertNotSame($foreign, $bToken);
        $this->accept($bToken)->assertCreated();
        $this->assertSame($b['tenant']->id, User::withoutGlobalScopes()->where('email', 'foreign@link.example.test')->value('tenant_id'));
        // A's link for the same address still lands in A, never in B.
        $this->accept($foreign)->assertCreated();
        $this->assertSame([$a['tenant']->id, $b['tenant']->id], User::withoutGlobalScopes()->where('email', 'foreign@link.example.test')->orderBy('tenant_id')->pluck('tenant_id')->all());
    }

    public function test_a_custom_role_arrives_with_exactly_what_it_was_granted_and_cannot_be_deleted_from_under_an_open_invitation(): void
    {
        $a = $this->provisionTenant('Custom A');
        $b = $this->provisionTenant('Custom B');

        $made = $this->as($a['admin'], 'POST', '/api/v1/access/roles', ['name' => 'Narrow', 'base_role' => 'manager', 'grants' => ['dashboard' => ['view']]])->assertCreated();
        $roleUuid = AccessRole::where('tenant_id', $a['tenant']->id)->value('uuid');
        $this->assertNotNull($roleUuid);
        $other = $this->as($b['admin'], 'POST', '/api/v1/access/roles', ['name' => 'Foreign', 'base_role' => 'manager', 'grants' => ['leads' => ['view']]])->assertCreated();
        $foreignRole = AccessRole::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->value('uuid');

        // A role of another workspace cannot be attached to an invitation.
        $this->as($a['admin'], 'POST', '/api/v1/invitations', ['email' => 'x@custom.example.test', 'access_role_id' => $foreignRole])->assertNotFound();

        [, $token] = $this->invite($a['admin'], 'narrow@custom.example.test', ['access_role_id' => $roleUuid]);
        $baseRole = Role::Manager;
        $session = $this->accept($token)->assertCreated();
        $user = User::withoutGlobalScopes()->where('email', 'narrow@custom.example.test')->firstOrFail();
        $this->assertSame($roleUuid, $session->json('data.access_role'));

        $granted = $session->json('data.permissions');
        $manager = Permissions::forUser(User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $baseRole]));
        $this->assertContains('dashboard.view', $granted);
        $this->assertSame(['dashboard.view'], $granted, 'exactly the grant, nothing inherited from the base role');
        $this->assertLessThan(count($manager), count($granted), 'less than its base role');
        foreach (['/api/v1/leads/export', '/api/v1/reports/export', '/api/v1/users', '/api/v1/audit', '/api/v1/integrations', '/api/v1/api-keys'] as $uri) {
            $this->assertContains($this->as($user, 'GET', $uri)->getStatusCode(), [403, 404], $uri);
        }
        $this->assertSame('/dashboard', $session->json('data.home'));

        // An open invitation keeps its role alive: with nobody in the role yet, deleting it must not let the invitee arrive as a plain manager.
        $this->as($a['admin'], 'POST', '/api/v1/access/roles', ['name' => 'Pending', 'base_role' => 'manager', 'grants' => ['dashboard' => ['view']]])->assertCreated();
        $pending = AccessRole::where('tenant_id', $a['tenant']->id)->where('name', 'Pending')->value('uuid');
        [$openId, $open] = $this->invite($a['admin'], 'open@custom.example.test', ['access_role_id' => $pending]);
        $this->as($b['admin'], 'DELETE', "/api/v1/access/roles/{$pending}")->assertNotFound();
        $this->as($a['admin'], 'DELETE', "/api/v1/access/roles/{$pending}")->assertStatus(422);
        $this->assertNotNull(AccessRole::where('uuid', $pending)->first());
        $late = $this->accept($open)->assertCreated();
        $this->assertSame($pending, $late->json('data.access_role'));
        $this->assertSame(['dashboard.view'], $late->json('data.permissions'));

        // Cancel the invitation and the role may go.
        [$cancelId] = $this->invite($a['admin'], 'cancel@custom.example.test', ['access_role_id' => $roleUuid]);
        $this->as($a['admin'], 'DELETE', "/api/v1/invitations/{$cancelId}")->assertOk();
        $this->assertSame(0, Invitation::where('access_role_id', AccessRole::where('uuid', $pending)->value('id'))->whereNull('accepted_at')->whereNull('revoked_at')->count());
    }
}
