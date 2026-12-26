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
}
