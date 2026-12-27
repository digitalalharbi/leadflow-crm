<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * What the screen decides to hide (`hidden_data` on /auth/me, the list the SPA reads) is exactly what the server
 * takes out of the lead list, for roles built in the matrix. Two workspaces: the same role built in the other one
 * changes nothing here.
 */
class CustomRoleFieldsUiEqualsServerTest extends TestCase
{
    use RefreshDatabase;

    private function holder(array $t, array $grants): User
    {
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/access/roles', ['name' => 'مخصص '.str()->random(4), 'base_role' => 'manager', 'grants' => $grants])->assertCreated()->json('data.role.id');
        $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => Role::Manager]);
        $this->actingAs($t['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $id])->assertOk();
        $this->app['auth']->forgetGuards();

        return $user->fresh();
    }

    public function test_the_screen_hides_exactly_what_the_server_withholds(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Fields A');
        $b = $this->provisionTenant('Fields B');
        $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'Plain Name', 'phone' => '0551239876', 'phone_normalized' => '+966551239876', 'email' => 'private.person@example.test', 'status' => 'new']));
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));

        $cases = [
            'no contacts' => [['leads' => ['view']], ['contacts', 'revenue', 'spend'], false],
            'contacts only' => [['leads' => ['view'], 'contacts' => ['view']], ['revenue', 'spend'], true],
            'everything read' => [['leads' => ['view'], 'contacts' => ['view'], 'spend' => ['view'], 'revenue' => ['view']], [], true],
        ];

        foreach ($cases as $label => [$grants, $hidden, $phoneShown]) {
            $user = $this->holder($a, $grants);

            $this->app['auth']->forgetGuards();
            $me = $this->actingAs($user)->getJson('/api/v1/auth/me')->assertOk()->json('data.hidden_data');
            $this->assertEqualsCanonicalizing($hidden, $me, "{$label}: what the screen is told to hide");

            $this->app['auth']->forgetGuards();
            $body = $this->actingAs($user)->getJson('/api/v1/leads')->assertOk()->getContent();
            $this->assertSame($phoneShown, str_contains($body, '551239876'), "{$label}: the server and the screen agree on the phone");
            $this->assertSame($phoneShown, str_contains($body, 'private.person'), "{$label}: the server and the screen agree on the e-mail");
            $this->assertStringNotContainsString('OTHER-WORKSPACE-LEAD', $body, "{$label}: another workspace");
        }
    }
}
