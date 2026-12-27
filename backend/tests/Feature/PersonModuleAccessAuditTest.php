<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PlatformAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The platform owner switching a module off (and back on) for one person: each change is on the platform trail with the
 * owner as actor, the person's workspace, and only the module, the permission and the answer; nothing else rides on the
 * row. Another workspace's person with the same role is untouched and has no row.
 */
class PersonModuleAccessAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_personal_module_change_is_on_the_platform_trail_without_extras(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Person Access A');
        $b = $this->provisionTenant('Person Access B');
        $repA = $this->makeUser($a['tenant'], Role::Sales);
        $repB = $this->makeUser($b['tenant'], Role::Sales);
        $owner = $this->makePlatformOwner();

        $this->actingAs($owner)->patchJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}/users/{$repA->uuid}/access", ['module' => 'visits', 'allowed' => false])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($owner)->patchJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}/users/{$repA->uuid}/access", ['module' => 'visits', 'allowed' => true])->assertOk();

        $rows = PlatformAuditLog::where('action', 'user.access_changed')->orderBy('id')->get();
        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertSame($owner->id, $row->actor_id);
            $this->assertSame($a['tenant']->id, $row->tenant_id);
            $this->assertEqualsCanonicalizing(['module', 'permission', 'allowed'], array_keys($row->changes), 'only what changed rides on the row');
            $this->assertSame('visits', $row->changes['module']);
        }

        $this->assertFalse($rows[0]->changes['allowed']);
        $this->assertTrue($rows[1]->changes['allowed']);
        $this->assertSame(0, PlatformAuditLog::where('tenant_id', $b['tenant']->id)->count(), 'the other workspace has no row');

        $this->app['auth']->forgetGuards();
        $this->actingAs($repB->fresh())->getJson('/api/v1/appointments')->assertOk();
    }
}
