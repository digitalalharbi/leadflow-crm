<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Permissions are read from the person on every request, not frozen into the session.
 * So lowering a role applies to a token issued before the change,
 * and it never reaches into another workspace.
 */
class RoleDowngradeAppliesAtOnceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_token_issued_to_a_manager_loses_the_audit_trail_the_moment_the_role_drops(): void
    {
        $a = $this->provisionTenant('Downgrade A');
        $b = $this->provisionTenant('Downgrade B');

        $manager = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Manager]);
        $otherManager = User::factory()->create(['tenant_id' => $b['tenant']->id, 'role' => Role::Manager]);

        $token = $manager->createToken('spa-test')->plainTextToken;
        $otherToken = $otherManager->createToken('spa-test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/audit')->assertOk();

        $manager->forceFill(['role' => Role::Sales])->save();
        app('auth')->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/audit')->assertForbidden();

        // The other workspace's manager, with the same role the first one had, is unaffected.
        app('auth')->forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/audit')->assertOk();
    }
}
