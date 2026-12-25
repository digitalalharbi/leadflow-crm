<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Meetings, and the stage move that must come with them.
 *
 * The behaviour worth protecting is that booking a meeting is enough: asking a
 * rep to record the meeting and then separately drag the card is the manual
 * step people forget, and the one that leaves the pipeline disagreeing with the
 * calendar.
 */
class AppointmentTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Meetings Co');
    }

    private function lead(array $attributes = []): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل الموعد',
            'phone_normalized' => '+9665000'.self::uniqueDigits(5),
            'status' => 'qualified',
        ], $attributes)));
    }

    public function test_booking_a_meeting_moves_the_lead_to_the_appointment_stage(): void
    {
        $lead = $this->lead();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', [
            'lead_id' => $lead->uuid,
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
            'location' => 'المكتب',
        ])->assertCreated();

        $this->assertSame('appointment', $lead->fresh()->status->value);
    }

    /** A handover call booked after the sale must not drag the lead backwards. */
    public function test_booking_never_moves_a_lead_backwards(): void
    {
        $lead = $this->lead(['status' => 'won']);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', [
            'lead_id' => $lead->uuid,
            'scheduled_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated();

        $this->assertSame('won', $lead->fresh()->status->value);
    }

    public function test_a_meeting_cannot_be_booked_in_the_past(): void
    {
        $lead = $this->lead();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', [
            'lead_id' => $lead->uuid,
            'scheduled_at' => now()->subHour()->toIso8601String(),
        ])->assertStatus(422);
    }

    public function test_the_meeting_is_assigned_to_whoever_owns_the_lead(): void
    {
        $rep = $this->makeUser($this->t['tenant']);
        $lead = $this->lead();
        $lead->forceFill(['assigned_to' => $rep->id])->saveQuietly();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', [
            'lead_id' => $lead->uuid,
            'scheduled_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated();

        $this->asTenant($this->t['tenant'], function () use ($rep) {
            $this->assertSame($rep->id, Appointment::first()->assigned_to);
        });
    }

    /**
     * The set a manager actually needs: the meeting time has passed and nobody
     * said what happened. Either a sale went unrecorded or a customer was not
     * met, and both are invisible without this.
     */
    public function test_a_past_meeting_with_no_outcome_is_listed_as_awaiting(): void
    {
        $lead = $this->lead();

        $this->asTenant($this->t['tenant'], function () use ($lead) {
            Appointment::create([
                'lead_id' => $lead->id,
                'assigned_to' => $this->t['admin']->id,
                'scheduled_at' => now()->subHours(3),
                'status' => 'scheduled',
            ]);
            Appointment::create([
                'lead_id' => $lead->id,
                'assigned_to' => $this->t['admin']->id,
                'scheduled_at' => now()->addDay(),
                'status' => 'scheduled',
            ]);
        });

        $awaiting = $this->actingAs($this->t['admin'])
            ->getJson('/api/v1/appointments?bucket=awaiting_outcome')
            ->assertOk()->json('data');

        $this->assertCount(1, $awaiting);
        $this->assertTrue($awaiting[0]['is_past']);
    }

    public function test_completing_a_meeting_records_when(): void
    {
        $lead = $this->lead();

        $appointment = $this->asTenant($this->t['tenant'], fn () => Appointment::create([
            'lead_id' => $lead->id,
            'assigned_to' => $this->t['admin']->id,
            'scheduled_at' => now()->subHour(),
        ]));

        $this->actingAs($this->t['admin'])
            ->patchJson("/api/v1/appointments/{$appointment->uuid}", [
                'status' => 'completed',
                'outcome_note' => 'حضر وطلب عرضًا',
            ])->assertOk();

        $this->assertNotNull($appointment->fresh()->completed_at);
    }

    /** Another workspace's meeting is not visible, by id or by list. */
    public function test_meetings_do_not_cross_tenants(): void
    {
        $other = $this->provisionTenant('Someone Else');

        $theirLead = $this->asTenant($other['tenant'], fn () => Lead::create([
            'full_name' => 'سر', 'phone_normalized' => '+966500111222', 'status' => 'qualified',
        ]));

        $theirs = $this->asTenant($other['tenant'], fn () => Appointment::create([
            'lead_id' => $theirLead->id,
            'scheduled_at' => now()->addDay(),
        ]));

        $this->actingAs($this->t['admin'])
            ->getJson('/api/v1/appointments')->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->t['admin'])
            ->patchJson("/api/v1/appointments/{$theirs->uuid}", ['status' => 'cancelled'])
            ->assertNotFound();
    }

    private function visit(Lead $lead, array $attributes): Appointment
    {
        return $this->asTenant($this->t['tenant'], function () use ($lead, $attributes) {
            $visit = new Appointment(['lead_id' => $lead->id, 'status' => 'requested', 'source' => 'customer', 'duration_minutes' => 60]);
            $visit->forceFill($attributes)->save();

            return $visit;
        });
    }

    public function test_the_summary_counts_every_visit_and_ranks_what_needs_someone_first(): void
    {
        $lead = $this->lead();
        // 130 visits: more than any page loads. 3 of them are the ones that need somebody.
        for ($i = 0; $i < 127; $i++) {
            $this->visit($lead, ['status' => 'confirmed', 'scheduled_at' => now()->addDays(3), 'requested_at' => now()->subDays(2)]);
        }
        $this->visit($lead, ['status' => 'requested', 'requested_at' => now()->subDays(3)]);
        $this->visit($lead, ['status' => 'completed', 'scheduled_at' => now()->subDays(3), 'completed_at' => now()->subDays(2), 'requested_at' => now()->subDays(5)]);
        $this->visit($lead, ['status' => 'no_show', 'scheduled_at' => now()->subDay(), 'no_show_at' => now()->subDay(), 'requested_at' => now()->subDays(5)]);

        $data = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments/summary')->assertOk()->json('data');

        $this->assertSame(127, $data['buckets']['upcoming']);
        $this->assertSame(1, $data['buckets']['requested']);
        $this->assertSame(1, $data['buckets']['needs_result']);
        $this->assertSame(1, $data['buckets']['no_show']);
        $this->assertSame(130, $data['funnel']['asked']);
        $this->assertSame(50, $data['no_show_rate']);
        $this->assertSame(['open' => 0, 'expiring' => 0], $data['holds']);
        $this->assertSame(3, $data['attention_total']);
        $this->assertSame(['unanswered', 'no_result', 'missed'], array_column($data['attention'], 'kind'));
    }

    public function test_more_than_two_hundred_waiting_visits_are_all_counted_and_the_longest_wait_leads(): void
    {
        $lead = $this->lead();
        for ($i = 0; $i < 205; $i++) {
            $this->visit($lead, ['status' => 'no_show', 'scheduled_at' => now()->subDays(2), 'no_show_at' => now()->subDays(2), 'requested_at' => now()->subDays(5)]);
        }
        $this->visit($lead, ['status' => 'requested', 'requested_at' => now()->subDays(2)]);
        $oldest = $this->visit($lead, ['status' => 'requested', 'requested_at' => now()->subDays(9)]);

        $data = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments/summary')->assertOk()->json('data');

        $this->assertSame(207, $data['attention_total']);
        $this->assertCount(5, $data['attention']);
        $this->assertSame($oldest->uuid, $data['attention'][0]['id']);
        $this->assertSame(['unanswered', 'unanswered', 'missed', 'missed', 'missed'], array_column($data['attention'], 'kind'));
    }

    public function test_the_summary_of_another_workspace_counts_nothing_of_this_one(): void
    {
        $this->visit($this->lead(), ['status' => 'requested', 'requested_at' => now()->subDays(3)]);
        $other = $this->provisionTenant('Other Co');

        $data = $this->actingAs($other['admin'])->getJson('/api/v1/appointments/summary')->assertOk()->json('data');

        $this->assertSame(0, $data['buckets']['requested']);
        $this->assertSame(0, $data['attention_total']);
        $this->assertSame([], $data['attention']);
        $this->assertSame(0, $data['holds']['open']);
    }

    public function test_the_summary_counts_holds_that_lapse_within_a_day_and_not_another_workspaces(): void
    {
        $lead = $this->lead();
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            foreach ([['pending', now()->addHours(5)], ['pending', now()->addDays(3)], ['confirmed', now()->addHours(2)], ['cancelled', now()->addHours(2)]] as [$status, $expires]) {
                $r = new Reservation(['lead_id' => $lead->id, 'status' => $status]);
                $r->forceFill(['expires_at' => $expires, 'reserved_at' => now()->subDay()])->save();
            }
        });

        $mine = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments/summary')->assertOk()->json('data.holds');
        $other = $this->actingAs($this->provisionTenant('Else Co')['admin'])->getJson('/api/v1/appointments/summary')->assertOk()->json('data.holds');

        $this->assertSame(['open' => 3, 'expiring' => 1], $mine);
        $this->assertSame(['open' => 0, 'expiring' => 0], $other);
    }
}
