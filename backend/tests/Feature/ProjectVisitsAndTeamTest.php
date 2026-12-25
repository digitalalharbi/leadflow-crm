<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The project page's visits and team tabs read two things: the visits of ONE project, and the project's own team.
 * Tenant isolation: another workspace's project id matches no visit here, and its visit never appears in this list.
 */
class ProjectVisitsAndTeamTest extends TestCase
{
    use RefreshDatabase;

    private function visit(array $tenant, Project $project, string $name): Appointment
    {
        return $this->asTenant($tenant['tenant'], function () use ($project, $name) {
            $lead = Lead::create(['full_name' => $name, 'phone' => '+9665'.random_int(10000000, 99999999), 'source' => 'manual', 'project_id' => $project->id]);

            return Appointment::create(['lead_id' => $lead->id, 'project_id' => $project->id, 'scheduled_at' => now()->addDay(), 'duration_minutes' => 30, 'status' => Appointment::CONFIRMED, 'source' => 'rep']);
        });
    }

    public function test_visits_can_be_narrowed_to_one_project_and_another_workspace_matches_nothing(): void
    {
        $a = $this->provisionTenant('A Co');
        $b = $this->provisionTenant('B Co');
        [$p1, $p2] = $this->asTenant($a['tenant'], fn () => [Project::create(['name' => 'أول']), Project::create(['name' => 'ثاني'])]);
        $pb = $this->asTenant($b['tenant'], fn () => Project::create(['name' => 'غريب']));
        $this->visit($a, $p1, 'عميل أول');
        $this->visit($a, $p2, 'عميل ثاني');
        $this->visit($b, $pb, 'عميل غريب');

        $one = $this->actingAs($a['admin'])->getJson("/api/v1/appointments?project_id={$p1->uuid}")->assertOk()->json('data');
        $this->assertCount(1, $one);
        $this->assertSame('أول', $one[0]['project']['name']);

        $this->assertCount(2, $this->actingAs($a['admin'])->getJson('/api/v1/appointments')->assertOk()->json('data'));
        $this->assertCount(0, $this->actingAs($a['admin'])->getJson("/api/v1/appointments?project_id={$pb->uuid}")->assertOk()->json('data'));
    }

    public function test_the_project_answers_with_its_team(): void
    {
        $a = $this->provisionTenant('A Co');
        $project = $this->asTenant($a['tenant'], fn () => Project::create(['name' => 'فريق']));
        $this->asTenant($a['tenant'], fn () => $project->team()->attach($a['admin']->id));

        $team = $this->actingAs($a['admin'])->getJson("/api/v1/projects/{$project->uuid}")->assertOk()->json('data.project.team');
        $this->assertCount(1, $team);
        $this->assertSame($a['admin']->uuid, $team[0]['id']);
    }
}
