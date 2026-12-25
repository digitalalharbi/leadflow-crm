<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Units and reservations are a property business's tools, not every company's. A company created as a general business
 * starts without them; a property company (or an older one) keeps them. The two workspaces never share the setting.
 */
class WorkspaceActivityTest extends TestCase
{
    use RefreshDatabase;

    private function create(User $owner, string $slug, ?string $activity)
    {
        return $this->actingAs($owner)->postJson('/api/v1/super-admin/tenants', array_filter([
            'company_name' => 'Co '.$slug, 'subdomain' => $slug, 'admin_name' => 'Admin '.$slug, 'admin_email' => "admin@{$slug}.test",
            'admin_password' => 'password123', 'activity' => $activity,
        ]));
    }

    public function test_a_general_business_starts_without_units_and_reservations_and_a_property_one_keeps_them(): void
    {
        $owner = $this->makePlatformOwner();
        $this->create($owner, 'clinic', 'general')->assertCreated();
        $this->create($owner, 'estate', 'real_estate')->assertCreated();
        $this->create($owner, 'legacy', null)->assertCreated();

        $modules = fn (string $slug) => Tenant::where('slug', $slug)->firstOrFail()->disabled_modules;
        $this->assertEqualsCanonicalizing(['reservations', 'units'], $modules('clinic'));
        $this->assertSame([], $modules('estate'));
        $this->assertSame([], $modules('legacy'));

        // The company that is not a property business is refused those routes; the one that is, is not.
        $clinicAdmin = User::where('email', 'admin@clinic.test')->firstOrFail();
        $estateAdmin = User::where('email', 'admin@estate.test')->firstOrFail();
        $this->app['auth']->forgetGuards();
        $this->actingAs($clinicAdmin)->getJson('/api/v1/reservations')->assertForbidden()->assertJsonPath('data.code', 'module_disabled');
        $this->app['auth']->forgetGuards();
        $this->actingAs($estateAdmin)->getJson('/api/v1/reservations')->assertOk();

        // The lead form stops asking a general business for a property type; the property company still gets it.
        $this->app['auth']->forgetGuards();
        $this->assertContains('field.property_type', $this->actingAs($clinicAdmin)->getJson('/api/v1/auth/me')->assertOk()->json('data.hidden_elements'));
        $this->app['auth']->forgetGuards();
        $this->assertNotContains('field.property_type', $this->actingAs($estateAdmin)->getJson('/api/v1/auth/me')->assertOk()->json('data.hidden_elements'));

        // Isolation: the clinic's setting did not touch the property company's (two workspaces).
        $this->assertNotSame($clinicAdmin->tenant_id, $estateAdmin->tenant_id);
    }

    public function test_an_unknown_activity_is_refused(): void
    {
        $this->create($this->makePlatformOwner(), 'odd', 'gardening')->assertUnprocessable();
    }
}
