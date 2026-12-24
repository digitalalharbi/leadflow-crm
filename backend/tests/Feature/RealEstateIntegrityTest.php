<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The real-estate template's guarantees: a unit is never held twice, a visit never collides where
 * the project asked for the check, and one workspace never sees another's calendar or units.
 */
class RealEstateIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    private Property $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Estate Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس', 'sales_template' => 'real_estate']));
        $this->unit = $this->asTenant($this->t['tenant'], fn () => Property::create(['project_id' => $this->project->id, 'code' => 'A-1', 'property_type' => 'apartment', 'price_minor' => 90_000_000]));
    }

    private function lead(?Project $project = null, ?int $owner = null): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'project_id' => ($project ?? $this->project)->id,
            'status' => 'contacted', 'assigned_to' => $owner ?? $this->t['admin']->id,
        ]));
    }

    private function book(Lead $lead, string $at, array $extra = [])
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => $at] + $extra);
    }

    public function test_a_second_visit_by_the_same_rep_in_the_same_window_is_refused_with_what_it_collides_with(): void
    {
        $at = now()->addDay()->startOfHour();
        $first = $this->book($this->lead(), $at->toIso8601String())->assertCreated()->json('data.appointment.id');

        $this->book($this->lead(), $at->copy()->addMinutes(30)->toIso8601String())
            ->assertStatus(409)
            ->assertJsonPath('errors.conflicts.0.kind', 'rep')
            ->assertJsonPath('errors.conflicts.0.appointment_id', $first);

        // Back to back is fine: the first one ends as the second begins.
        $this->book($this->lead(), $at->copy()->addMinutes(60)->toIso8601String())->assertCreated();
    }

    public function test_a_unit_is_not_shown_to_two_parties_at_once_even_with_different_reps(): void
    {
        $other = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $at = now()->addDays(2)->startOfHour();
        $this->book($this->lead(), $at->toIso8601String(), ['property_id' => $this->unit->uuid])->assertCreated();

        $this->book($this->lead(owner: $other->id), $at->toIso8601String(), ['property_id' => $this->unit->uuid])
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.kind', 'unit');
    }

    public function test_a_manager_can_go_past_a_collision_and_it_is_on_the_record_but_a_rep_cannot(): void
    {
        $at = now()->addDays(3)->startOfHour();
        $this->book($this->lead(), $at->toIso8601String())->assertCreated();

        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $mine = $this->lead(owner: $this->t['admin']->id);
        // A rep asking to override is simply refused: only someone who sees the whole floor may.
        $this->actingAs($rep)->postJson('/api/v1/appointments', ['lead_id' => $mine->uuid, 'scheduled_at' => $at->toIso8601String(), 'override_conflicts' => true])->assertStatus(403);

        $this->book($mine, $at->toIso8601String(), ['override_conflicts' => true])->assertCreated();
        $this->assertSame(1, \DB::table('lead_activities')->where('lead_id', $mine->id)->where(\DB::raw('meta::text'), 'like', '%conflict_override%')->count());
    }

    public function test_capacity_per_slot_stops_a_project_from_hosting_more_than_it_can(): void
    {
        $this->asTenant($this->t['tenant'], fn () => $this->project->update(['sales_template_config' => ['visit_rules' => ['rep_overlap' => false, 'unit_overlap' => false, 'capacity_per_slot' => 2]]]));
        $at = now()->addDays(4)->startOfHour();
        $this->book($this->lead(), $at->toIso8601String())->assertCreated();
        $this->book($this->lead(), $at->toIso8601String())->assertCreated();
        $this->book($this->lead(), $at->toIso8601String())->assertStatus(409)->assertJsonPath('errors.conflicts.0.kind', 'capacity');
    }

    public function test_a_cancelled_visit_frees_the_slot_and_a_plain_project_is_never_checked(): void
    {
        $at = now()->addDays(5)->startOfHour();
        $id = $this->book($this->lead(), $at->toIso8601String())->assertCreated()->json('data.appointment.id');
        $this->actingAs($this->t['admin'])->postJson("/api/v1/appointments/{$id}/transition", ['to' => 'cancelled'])->assertOk();
        $this->book($this->lead(), $at->toIso8601String())->assertCreated();

        $plain = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'عام']));
        $this->book($this->lead($plain), $at->toIso8601String())->assertCreated();
        $this->book($this->lead($plain), $at->toIso8601String())->assertCreated();
    }

    public function test_rescheduling_into_a_taken_slot_is_refused_and_the_visit_stays_where_it_was(): void
    {
        $at = now()->addDays(6)->startOfHour();
        $this->book($this->lead(), $at->toIso8601String())->assertCreated();
        $id = $this->book($this->lead(), $at->copy()->addHours(3)->toIso8601String())->assertCreated()->json('data.appointment.id');

        $this->actingAs($this->t['admin'])->postJson("/api/v1/appointments/{$id}/transition", ['to' => 'rescheduled', 'scheduled_at' => $at->toIso8601String()])->assertStatus(409);
        $this->assertSame('confirmed', $this->asTenant($this->t['tenant'], fn () => Appointment::where('uuid', $id)->value('status')));
    }

    public function test_a_unit_held_by_one_lead_cannot_be_held_by_another_even_if_its_flag_says_available(): void
    {
        $a = $this->lead();
        $b = $this->lead();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $a->uuid, 'property_id' => $this->unit->uuid])->assertCreated();

        // The flag drifted (a hand edit, an old import): the open reservation is still the truth.
        $this->asTenant($this->t['tenant'], fn () => Property::whereKey($this->unit->id)->update(['status' => 'available']));
        $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $b->uuid, 'property_id' => $this->unit->uuid])->assertStatus(422);
        $this->assertSame(1, $this->asTenant($this->t['tenant'], fn () => Reservation::where('property_id', $this->unit->id)->count()));
    }

    public function test_a_held_unit_cannot_be_put_back_on_the_market_by_hand_and_a_status_change_records_who_confirmed_it(): void
    {
        $lead = $this->lead();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $lead->uuid, 'property_id' => $this->unit->uuid])->assertCreated();
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/properties/{$this->unit->uuid}", ['status' => 'available'])->assertStatus(422);

        $free = $this->asTenant($this->t['tenant'], fn () => Property::create(['project_id' => $this->project->id, 'code' => 'A-2', 'property_type' => 'villa']));
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/properties/{$free->uuid}", ['status' => 'hidden', 'unit_type' => '3BR'])->assertOk()
            ->assertJsonPath('data.property.availability.verified', true)->assertJsonPath('data.property.unit_type', '3BR');
    }

    public function test_the_hold_lasts_as_long_as_the_project_template_says(): void
    {
        $this->asTenant($this->t['tenant'], fn () => $this->project->update(['sales_template_config' => ['hold_days' => 7]]));
        $id = $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $this->lead()->uuid, 'property_id' => $this->unit->uuid])->assertCreated()->json('data.reservation.id');
        $expires = $this->asTenant($this->t['tenant'], fn () => Reservation::where('uuid', $id)->value('expires_at'));
        $this->assertEqualsWithDelta(7, now()->diffInDays($expires, false), 0.1);
    }

    public function test_another_workspace_sees_neither_the_visits_nor_the_units_nor_collides_with_them(): void
    {
        $at = now()->addDays(7)->startOfHour();
        $this->book($this->lead(), $at->toIso8601String(), ['property_id' => $this->unit->uuid])->assertCreated();

        $b = $this->provisionTenant('Other Co');
        $this->actingAs($b['admin'])->getJson('/api/v1/appointments')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($b['admin'])->patchJson("/api/v1/properties/{$this->unit->uuid}", ['status' => 'hidden'])->assertNotFound();
        $this->actingAs($b['admin'])->postJson('/api/v1/reservations', ['lead_id' => $this->lead()->uuid])->assertNotFound();

        // Their own project, same instant: no collision with a stranger's calendar.
        $bp = $this->asTenant($b['tenant'], fn () => Project::create(['name' => 'ب', 'sales_template' => 'real_estate']));
        $bl = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'ب', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'project_id' => $bp->id, 'status' => 'contacted', 'assigned_to' => $b['admin']->id]));
        $this->actingAs($b['admin'])->postJson('/api/v1/appointments', ['lead_id' => $bl->uuid, 'scheduled_at' => $at->toIso8601String()])->assertCreated();
    }
}
