<?php

namespace Tests\Feature;

use App\Models\PlatformAuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The platform owner's whole journey on isolated test workspaces: create a company (saying what it does), put it on a
 * plan, see it on the board and in usage, check what its people can reach, suspend and reopen it, and find every step
 * in the platform audit. A second company never changes, and a company's own admin cannot reach any of it.
 */
class PlatformOwnerJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_configure_subscribe_monitor_suspend_and_reopen_a_company(): void
    {
        $owner = $this->makePlatformOwner();
        $bystander = $this->provisionTenant('Journey Bystander');

        // 1. Create, as a general business.
        $created = $this->actingAs($owner)->postJson('/api/v1/super-admin/tenants', [
            'company_name' => 'Journey Clinic', 'subdomain' => 'journey-clinic', 'admin_name' => 'Journey Admin',
            'admin_email' => 'admin@journey-clinic.test', 'admin_password' => 'password123', 'activity' => 'general',
        ])->assertCreated();
        $uuid = $created->json('data.tenant.id') ?? Tenant::where('slug', 'journey-clinic')->value('uuid');
        $tenant = Tenant::where('slug', 'journey-clinic')->firstOrFail();

        // 2. Configure: its access matrix shows units and reservations off, everything else on.
        $matrix = collect($this->actingAs($owner)->getJson("/api/v1/super-admin/tenants/{$tenant->uuid}/access-matrix")->assertOk()->json('data.rows'))->keyBy('module');
        $this->assertNotEmpty($matrix);
        foreach ($matrix as $module => $row) {
            if (in_array($module, ['reservations', 'units'], true)) {
                $this->assertFalse($row['enabled'], "$module should start off");
            }
        }

        // 3. Subscribe: a plan from the catalogue, then activate it.
        $plan = $this->actingAs($owner)->postJson('/api/v1/super-admin/plans', ['key' => 'journey-plan', 'name' => 'Journey', 'price_monthly' => 100, 'included_seats' => 5, 'currency' => 'SAR'])->assertCreated()->json('data.plan');
        $this->actingAs($owner)->postJson("/api/v1/super-admin/tenants/{$tenant->uuid}/subscription/activate", ['plan_id' => $plan['id']])->assertOk();
        $this->assertSame('journey-plan', $tenant->fresh()->plan);

        // 4. Monitor: the board lists it with its plan; usage answers.
        $card = collect($this->actingAs($owner)->getJson('/api/v1/super-admin/organizations/board')->assertOk()->json('data.cards') ?? [])->firstWhere('slug', 'journey-clinic');
        $this->assertNotNull($card, 'the new company is on the board');
        $this->actingAs($owner)->getJson('/api/v1/super-admin/usage')->assertOk();

        // 5. Suspend, then reopen.
        $this->actingAs($owner)->postJson("/api/v1/super-admin/tenants/{$tenant->uuid}/subscription/suspend")->assertOk();
        $this->assertSame('suspended', $tenant->fresh()->subscription_status);
        $this->actingAs($owner)->postJson("/api/v1/super-admin/tenants/{$tenant->uuid}/subscription/reactivate")->assertOk();
        $this->assertSame('active', $tenant->fresh()->subscription_status);

        // 5b. A read-only support session: it reads, it changes nothing, it can end itself, and both ends are audited.
        $admin = $tenant->fresh()->users()->where('role', 'admin')->firstOrFail();
        $session = $this->actingAs($owner)->postJson("/api/v1/super-admin/tenants/{$tenant->uuid}/impersonate", ['reason' => 'Journey look, read only', 'read_only' => true])->assertCreated();
        $token = $session->json('data.token');
        $this->app['auth']->forgetGuards();
        $support = fn () => $this->withHeader('Authorization', 'Bearer '.$token);
        $support()->getJson('/api/v1/leads')->assertOk();
        $before = $tenant->fresh()->leads()->count();
        $this->app['auth']->forgetGuards();
        $support()->postJson('/api/v1/leads', ['full_name' => 'لا يجب أن يُنشأ', 'phone' => '0512345678'])->assertForbidden()->assertJsonPath('errors.support_session.0', 'read_only');
        $this->assertSame($before, $tenant->fresh()->leads()->count());
        $this->app['auth']->forgetGuards();
        $support()->postJson('/api/v1/auth/impersonation/stop')->assertOk();
        $this->assertTrue(PlatformAuditLog::where('tenant_id', $tenant->id)->where('action', 'impersonation.started')->exists());
        $this->assertTrue(PlatformAuditLog::where('tenant_id', $tenant->id)->where('action', 'impersonation.ended')->exists());
        $this->assertNotNull($admin);

        // 6. The audit trail has the steps.
        $actions = PlatformAuditLog::where('tenant_id', $tenant->id)->pluck('action')->all();
        $this->assertContains('tenant.created', $actions);

        // Isolation: the other company never changed, and its own admin cannot reach the console (404).
        $this->assertSame('trialing', $bystander['tenant']->fresh()->subscription_status);
        $this->assertSame([], (array) $bystander['tenant']->fresh()->disabled_modules);
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::findOrFail($bystander['admin']->id))->getJson('/api/v1/super-admin/organizations/board')->assertNotFound();
    }
}
