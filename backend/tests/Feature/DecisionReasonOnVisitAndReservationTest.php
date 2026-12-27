<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The same optional "why" (500 characters) on booking a visit, asking for one and holding a unit as on a stage change: kept on the
 * journey entry, never on the visit or the hold, absent when nobody wrote one. Fixed far-future dates, no clock arithmetic.
 */
class DecisionReasonOnVisitAndReservationTest extends TestCase
{
    use RefreshDatabase;

    private const AT = '2099-03-10T10:00:00+03:00';

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class, LeadStageChanged::class, LeadWon::class]);
    }

    private function lead(array $t): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $t['admin']->id]));
    }

    private function reasonsOf(Lead $lead): array
    {
        return DB::table('lead_activities')->where('lead_id', $lead->id)->whereNotNull('decision_reason')->orderBy('id')->pluck('decision_reason', 'type')->all();
    }

    public function test_a_booked_visit_a_visit_request_and_a_hold_keep_the_reason_and_work_without_one(): void
    {
        $a = $this->provisionTenant('Why Visit A');
        $booked = $this->lead($a);
        $asked = $this->lead($a);
        $held = $this->lead($a);
        $plain = $this->lead($a);

        $this->actingAs($a['admin']);
        $this->postJson('/api/v1/appointments', ['lead_id' => $booked->uuid, 'scheduled_at' => self::AT, 'override_conflicts' => true, 'decision_reason' => 'طلب زيارة الموقع'])->assertCreated();
        $this->postJson('/api/v1/appointments', ['lead_id' => $asked->uuid, 'decision_reason' => 'يبي يشوف الوحدة'])->assertCreated();
        $this->postJson('/api/v1/reservations', ['lead_id' => $held->uuid, 'decision_reason' => 'دفع العربون'])->assertCreated();
        $this->postJson('/api/v1/appointments', ['lead_id' => $plain->uuid, 'scheduled_at' => self::AT, 'override_conflicts' => true])->assertCreated();
        $this->postJson('/api/v1/reservations', ['lead_id' => $plain->uuid])->assertCreated();

        $this->assertContains('طلب زيارة الموقع', $this->reasonsOf($booked));
        $this->assertContains('يبي يشوف الوحدة', $this->reasonsOf($asked));
        $this->assertContains('دفع العربون', $this->reasonsOf($held));
        $this->assertSame([], $this->reasonsOf($plain));
        // Never on the visit or the hold themselves.
        $this->assertFalse(Schema::hasColumn('appointments', 'decision_reason'));
        $this->assertFalse(Schema::hasColumn('reservations', 'decision_reason'));
    }

    public function test_a_requested_visit_that_gets_its_time_keeps_the_reason_and_a_long_one_is_refused(): void
    {
        $a = $this->provisionTenant('Why Visit B');
        $lead = $this->lead($a);

        $this->actingAs($a['admin']);
        $uuid = $this->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid])->assertCreated()->json('data.appointment.id');
        $this->postJson("/api/v1/appointments/{$uuid}/transition", ['to' => 'confirmed', 'scheduled_at' => self::AT, 'override_conflicts' => true, 'decision_reason' => 'اتفقنا على موعد'])->assertOk();
        $this->assertContains('اتفقنا على موعد', $this->reasonsOf($lead));

        $this->postJson('/api/v1/appointments', ['lead_id' => $this->lead($a)->uuid, 'decision_reason' => str_repeat('س', 501)])->assertUnprocessable();
        $this->postJson('/api/v1/reservations', ['lead_id' => $this->lead($a)->uuid, 'decision_reason' => str_repeat('س', 501)])->assertUnprocessable();
    }

    public function test_another_workspace_cannot_attach_a_reason_to_a_lead_it_does_not_own(): void
    {
        $a = $this->provisionTenant('Why Visit C');
        $b = $this->provisionTenant('Why Visit D');
        $foreign = $this->lead($b);

        $this->actingAs($a['admin']);
        $this->postJson('/api/v1/appointments', ['lead_id' => $foreign->uuid, 'decision_reason' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/reservations', ['lead_id' => $foreign->uuid, 'decision_reason' => 'x'])->assertNotFound();
        $this->assertSame([], $this->reasonsOf($foreign));
    }
}
