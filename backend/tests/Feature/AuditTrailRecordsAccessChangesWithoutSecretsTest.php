<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * Changes to roles, a person's role, API keys and new accounts are written to the audit trail, and what is written
 * never holds a secret: not the key's plain value (shown once, at issue and at rotation), not a password. The other
 * workspace's trail shows none of it.
 */
class AuditTrailRecordsAccessChangesWithoutSecretsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Zq9!plainSecretXyz';

    public function test_access_changes_are_recorded_and_hold_no_secret(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Audit Access A');
        $b = $this->provisionTenant('Audit Access B');
        $this->actingAs($a['admin']);

        $roleId = $this->postJson('/api/v1/access/roles', ['name' => 'R1', 'base_role' => 'manager', 'grants' => ['leads' => ['view']]])->assertCreated()->json('data.role.id');
        $roleKey = $this->postJson('/api/v1/access/roles', ['name' => 'R2', 'base_role' => 'manager', 'grants' => ['leads' => ['view']]])->assertCreated()->json('data.role.key');
        $this->patchJson("/api/v1/access/roles/{$roleKey}", ['name' => 'R2b', 'grants' => ['leads' => ['view', 'edit']]])->assertOk();

        $person = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => 'manager']);
        $this->patchJson("/api/v1/users/{$person->uuid}", ['role' => 'sales'])->assertOk();

        $issued = $this->postJson('/api/v1/api-keys', ['name' => 'K1', 'scopes' => [ApiKey::SCOPES[0]]])->assertCreated();
        $plain = $issued->json('data.plain');
        $rotated = $this->postJson('/api/v1/api-keys/'.$issued->json('data.key.id').'/rotate')->assertSuccessful();
        $plainAfter = $rotated->json('data.plain');
        $revokeId = $rotated->json('data.key.id') ?? $issued->json('data.key.id');
        $this->deleteJson("/api/v1/api-keys/{$revokeId}")->assertSuccessful();

        $this->deleteJson("/api/v1/access/roles/{$roleId}")->assertSuccessful();
        $this->postJson('/api/v1/users', ['name' => 'New Person', 'email' => 'new.person@example.test', 'role' => 'sales', 'password' => self::PASSWORD]);

        $this->assertNotEmpty($plain);
        $this->assertNotEmpty($plainAfter);

        $rows = AuditLog::withoutGlobalScopes()->where('tenant_id', $a['tenant']->id)->get();
        $actions = $rows->pluck('action')->unique()->all();

        foreach (['access.role_created', 'access.role_updated', 'access.role_deleted', 'user.role_changed', 'api_key.created', 'api_key.rotated', 'user.created'] as $expected) {
            $this->assertContains($expected, $actions, "{$expected} is on the trail");
        }

        $everything = json_encode($rows->map->toArray()->all());
        foreach ([$plain, $plainAfter, self::PASSWORD] as $secret) {
            $this->assertStringNotContainsString($secret, $everything, 'a secret on the audit trail');
        }

        $theirs = json_encode(AuditLog::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->get()->map->toArray()->all());
        $this->assertStringNotContainsString('api_key.created', $theirs);
        $this->assertStringNotContainsString('access.role_created', $theirs);
    }
}
