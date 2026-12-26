<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * When a session must end, it ends for that person or that workspace and for nobody beside them.
 * Each case runs with two workspaces holding a live token each: the one affected is refused, the other still reads.
 */
class SessionsEndTwoWorkspacesTest extends TestCase
{
    use RefreshDatabase;

    private function asToken(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_a_password_change_ends_the_other_devices_of_that_person_only(): void
    {
        $a = $this->provisionTenant('Pass A');
        $b = $this->provisionTenant('Pass B');
        $otherDevice = $a['admin']->createToken('spa-other')->plainTextToken;
        $thisDevice = $a['admin']->createToken('spa-this')->plainTextToken;
        $inB = $b['admin']->createToken('spa-b')->plainTextToken;

        $this->asToken($thisDevice)->postJson('/api/v1/auth/password', [
            'current_password' => 'password123', 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456',
        ])->assertOk();

        $this->asToken($otherDevice)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asToken($thisDevice)->getJson('/api/v1/auth/me')->assertOk();
        $this->asToken($inB)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_deactivating_a_person_ends_their_sessions_and_not_another_workspaces(): void
    {
        $a = $this->provisionTenant('Off A');
        $b = $this->provisionTenant('Off B');
        $rep = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);
        $repToken = $rep->createToken('spa-rep')->plainTextToken;
        $inB = $b['admin']->createToken('spa-b')->plainTextToken;

        $this->asToken($repToken)->getJson('/api/v1/auth/me')->assertOk();

        $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$rep->uuid}", ['is_active' => false])->assertOk();

        $this->asToken($repToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asToken($inB)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_suspending_a_workspace_ends_all_its_sessions_and_only_its_own(): void
    {
        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Hold A');
        $b = $this->provisionTenant('Hold B');
        $rep = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Sales]);
        $adminToken = $a['admin']->createToken('spa-a')->plainTextToken;
        $repToken = $rep->createToken('spa-rep')->plainTextToken;
        $inB = $b['admin']->createToken('spa-b')->plainTextToken;

        $this->actingAs($owner)->patchJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}", ['is_active' => false])->assertOk();

        $this->asToken($adminToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asToken($repToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asToken($inB)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_the_device_list_ends_one_session_and_lists_only_the_persons_own(): void
    {
        $a = $this->provisionTenant('Devices A');
        $b = $this->provisionTenant('Devices B');
        $mine = $a['admin']->createToken('spa-mine')->plainTextToken;
        $old = $a['admin']->createToken('spa-old');
        $inB = $b['admin']->createToken('spa-b');

        $list = $this->asToken($mine)->getJson('/api/v1/auth/security/sessions')->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->map(fn ($i) => (string) $i);
        $this->assertNotContains((string) $inB->accessToken->id, $ids->all());

        // Ending a session of another workspace's person is not found, not refused: it is not there for this person.
        $this->asToken($mine)->deleteJson('/api/v1/auth/security/sessions/'.$inB->accessToken->id)->assertNotFound();
        $this->asToken($inB->plainTextToken)->getJson('/api/v1/auth/me')->assertOk();

        $this->asToken($mine)->deleteJson('/api/v1/auth/security/sessions/'.$old->accessToken->id)->assertOk();
        $this->asToken($old->plainTextToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
}
