<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AccessRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The first-day checklist is part of the settings area (RoutePermission: onboarding => settings) and of seeing the whole
 * workspace. The home screen asks for exactly that before it calls: a manager without settings.view is refused here, so
 * the screen never sends the call (OnboardingChecklist.test.tsx).
 */
class OnboardingChecklistAccessTest extends TestCase
{
    use RefreshDatabase;

    private function manager(array $tenant, array $grants)
    {
        $role = $this->asTenant($tenant['tenant'], fn () => AccessRole::create(['key' => 'mgr-'.count($grants), 'name' => 'مدير', 'base_role' => 'manager', 'project_scoped' => false, 'external' => false, 'grants' => $grants]));

        return $this->makeUser($tenant['tenant'], Role::Manager, ['access_role_id' => $role->id]);
    }

    public function test_a_manager_without_settings_view_is_refused_and_one_with_it_is_served(): void
    {
        $a = $this->provisionTenant('Checklist Co');

        $without = $this->manager($a, ['dashboard' => ['view'], 'leads' => ['view']]);
        $this->actingAs($without)->getJson('/api/v1/onboarding/checklist')->assertForbidden();

        $with = $this->manager($a, ['dashboard' => ['view'], 'leads' => ['view'], 'settings' => ['view']]);
        $this->actingAs($with)->getJson('/api/v1/onboarding/checklist')->assertOk();
    }
}
