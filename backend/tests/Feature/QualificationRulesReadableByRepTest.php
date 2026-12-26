<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rep reads the qualification rules their customers are judged by, and cannot change them. Another workspace's rules and
 * projects never show.
 */
class QualificationRulesReadableByRepTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_rep_reads_the_rules_but_cannot_change_them(): void
    {
        $a = $this->provisionTenant('Rules A');
        $b = $this->provisionTenant('Rules B');
        $rep = $this->makeUser($a['tenant'], Role::Sales);

        $this->actingAs($a['admin'])->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 2])->assertOk();
        $this->actingAs($b['admin'])->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 5])->assertOk();

        $this->actingAs($rep);
        $this->getJson('/api/v1/qualification/rules')->assertOk()
            ->assertJsonPath('data.min_matches', 2)
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonMissingPath('data.reasons');
        $this->patchJson('/api/v1/settings/qualification-rules', ['min_matches' => 1])->assertForbidden();
    }

    public function test_another_workspaces_project_is_not_found(): void
    {
        $a = $this->provisionTenant('Rules C');
        $b = $this->provisionTenant('Rules D');
        $rep = $this->makeUser($a['tenant'], Role::Sales);
        $foreign = $this->asTenant($b['tenant'], fn () => Project::create(['name' => 'مشروع']));

        $this->actingAs($rep)->getJson('/api/v1/qualification/rules?project='.$foreign->uuid)->assertNotFound();
    }

    public function test_nine_roles_two_workspaces_only_the_inside_roles_that_work_on_customers_read_it(): void
    {
        $a = $this->provisionTenant('Rules E');
        $b = $this->provisionTenant('Rules F');
        $this->actingAs($a['admin'])->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 2])->assertOk();
        $this->actingAs($b['admin'])->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 5])->assertOk();

        $inside = [Role::Admin, Role::Manager, Role::MarketingManager, Role::SalesManager, Role::ProjectManager, Role::Sales];
        $refused = [Role::Finance, Role::ClientViewer, Role::BrokerViewer];

        foreach ($inside as $role) {
            $user = $role === Role::Admin ? $a['admin'] : $this->makeUser($a['tenant'], $role);
            $this->actingAs($user)->getJson('/api/v1/qualification/rules')->assertOk()->assertJsonPath('data.min_matches', 2);
        }

        foreach ($refused as $role) {
            $this->actingAs($this->makeUser($a['tenant'], $role))->getJson('/api/v1/qualification/rules')->assertForbidden();
        }

        // The other workspace reads its own rules, never this one's.
        $this->actingAs($this->makeUser($b['tenant'], Role::Sales))->getJson('/api/v1/qualification/rules')->assertOk()->assertJsonPath('data.min_matches', 5);
        $this->actingAs($this->makeUser($b['tenant'], Role::ClientViewer))->getJson('/api/v1/qualification/rules')->assertForbidden();
    }

    public function test_a_custom_inside_role_reads_and_a_custom_outside_role_is_refused(): void
    {
        $a = $this->provisionTenant('Rules G');
        $b = $this->provisionTenant('Rules H');
        $this->actingAs($a['admin'])->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 3])->assertOk();

        $build = fn (array $over) => $this->actingAs($a['admin'])->postJson('/api/v1/access/roles', $over + [
            'name' => 'Role '.str()->random(4), 'base_role' => 'sales_manager',
            'grants' => ['dashboard' => ['view'], 'leads' => ['view']],
        ])->assertCreated()->json('data.role.id');
        $hold = function (string $roleId) use ($a) {
            $user = $this->makeUser($a['tenant'], Role::Sales);
            $this->actingAs($a['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $roleId])->assertOk();

            return $user->fresh();
        };

        $inside = $hold($build(['external' => false]));
        $outside = $hold($build(['external' => true]));

        $this->actingAs($inside)->getJson('/api/v1/qualification/rules')->assertOk()->assertJsonPath('data.min_matches', 3);
        $this->actingAs($outside)->getJson('/api/v1/qualification/rules')->assertForbidden();

        // Another workspace's inside role reads its own rules, never this workspace's.
        $this->actingAs($b['admin'])->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 1])->assertOk();
        $foreign = $this->makeUser($b['tenant'], Role::Sales);
        $this->actingAs($foreign)->getJson('/api/v1/qualification/rules')->assertOk()->assertJsonPath('data.min_matches', 1);
    }
}
