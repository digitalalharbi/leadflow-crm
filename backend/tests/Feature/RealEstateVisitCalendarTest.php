<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The visits calendar: a window of days, one person's diary, and handing a visit over without double-booking them. */
class RealEstateVisitCalendarTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Calendar Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس', 'sales_template' => 'real_estate']));
    }

    private function book(int $owner, string $at): string
    {
        $lead = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665515'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'status' => 'contacted', 'assigned_to' => $owner]));

        return $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => $at, 'override_conflicts' => true])->assertCreated()->json('data.appointment.id');
    }

    public function test_the_calendar_window_and_one_persons_diary_narrow_the_list(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $day = now()->addDays(2)->setTime(10, 0);
        $mine = $this->book($this->t['admin']->id, $day->toIso8601String());
        $theirs = $this->book($rep->id, $day->copy()->addHours(3)->toIso8601String());
        $later = $this->book($this->t['admin']->id, now()->addDays(20)->toIso8601String());

        $window = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments?from='.$day->toDateString().'&to='.$day->toDateString())->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$mine, $theirs], array_column($window, 'id'));
        $this->assertNotContains($later, array_column($window, 'id'));

        $one = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments?from='.$day->toDateString().'&to='.$day->toDateString().'&assignee='.$rep->uuid)->assertOk()->json('data');
        $this->assertSame([$theirs], array_column($one, 'id'));
    }

    public function test_handing_a_visit_to_someone_busy_is_refused_unless_a_manager_overrides(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $at = now()->addDays(2)->setTime(11, 0)->toIso8601String();
        $this->book($rep->id, $at);
        $visit = $this->book($this->t['admin']->id, $at);

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/appointments/{$visit}", ['assigned_to' => $rep->uuid])
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.kind', 'rep');
        $this->assertNotSame($rep->id, $this->asTenant($this->t['tenant'], fn () => Appointment::where('uuid', $visit)->value('assigned_to')));

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/appointments/{$visit}", ['assigned_to' => $rep->uuid, 'override_conflicts' => true])->assertOk();
        $this->assertSame($rep->id, $this->asTenant($this->t['tenant'], fn () => Appointment::where('uuid', $visit)->value('assigned_to')));
    }

    public function test_a_rep_cannot_hand_visits_around(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $lead = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665516'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'status' => 'contacted', 'assigned_to' => $rep->id]));
        $visit = $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => now()->addDays(4)->toIso8601String()])->assertCreated()->json('data.appointment.id');

        $this->actingAs($rep)->patchJson("/api/v1/appointments/{$visit}", ['assigned_to' => $this->t['admin']->uuid])->assertForbidden();
    }

    public function test_another_workspace_cannot_be_handed_a_visit_or_see_this_calendar(): void
    {
        $visit = $this->book($this->t['admin']->id, now()->addDays(2)->setTime(9, 0)->toIso8601String());
        $other = $this->provisionTenant('Elsewhere Co');

        // Their person is not found inside our workspace.
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/appointments/{$visit}", ['assigned_to' => $other['admin']->uuid])->assertNotFound();
        // And their calendar is empty of our visits.
        $this->assertSame([], $this->actingAs($other['admin'])->getJson('/api/v1/appointments?from='.now()->toDateString().'&to='.now()->addDays(30)->toDateString())->assertOk()->json('data'));
    }
}
