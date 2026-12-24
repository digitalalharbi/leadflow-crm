<?php

namespace Tests\Feature;

use App\Domain\Visits\ReservationService;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\DealEntry;
use App\Models\DealStep;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Offer → booking → closing, the hold with its clock, the confirmed cost and revenue behind the owner report, and the
 * tie of the real-estate report to the ready report templates. One workspace never sees another's steps or figures.
 */
class RealEstateClosingTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Closing Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس', 'sales_template' => 'real_estate']));
    }

    private function unit(string $code = 'A-1', array $extra = []): Property
    {
        return $this->asTenant($this->t['tenant'], fn () => Property::create($extra + ['project_id' => $this->project->id, 'code' => $code, 'property_type' => 'apartment', 'price_minor' => 80_000_000]));
    }

    private function lead(array $extra = []): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create($extra + [
            'full_name' => 'عميل', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'project_id' => $this->project->id,
            'status' => 'contacted', 'assigned_to' => $this->t['admin']->id,
        ]));
    }

    private function steps(Lead $lead, string $verb = 'post', array $body = [], string $path = ''): TestResponse
    {
        return $this->actingAs($this->t['admin'])->{$verb.'Json'}("/api/v1/leads/{$lead->uuid}/deal-steps{$path}", $body);
    }

    public function test_an_offer_moves_the_customer_to_negotiation_and_a_refusal_needs_its_reason(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();

        $step = $this->steps($lead, 'post', ['kind' => 'offer', 'property_id' => $unit->uuid, 'amount' => 750000, 'valid_days' => 7])->assertCreated()->json('data.step');
        $this->assertSame('negotiation', $lead->refresh()->status->value);
        $this->assertSame(['accept', 'reject', 'withdraw'], $step['moves']);

        // A second open offer is refused: one offer at a time.
        $this->steps($lead, 'post', ['kind' => 'offer'])->assertStatus(422);

        $this->steps($lead, 'post', ['decision' => 'reject'], "/{$step['id']}/decide")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->steps($lead, 'post', ['decision' => 'reject', 'reason' => 'السعر مرتفع'], "/{$step['id']}/decide")->assertOk();

        $this->assertSame('rejected', DealStep::where('uuid', $step['id'])->value('status'));
        $this->assertSame('السعر مرتفع', DealStep::where('uuid', $step['id'])->value('reason'));
        // A decided offer cannot be decided again.
        $this->steps($lead, 'post', ['decision' => 'accept'], "/{$step['id']}/decide")->assertStatus(422);
    }

    public function test_an_offer_for_a_reserved_unit_is_refused(): void
    {
        $unit = $this->unit('B-2', ['status' => 'reserved']);

        $this->steps($this->lead(), 'post', ['kind' => 'offer', 'property_id' => $unit->uuid])->assertStatus(422)->assertJsonValidationErrors('property_id');
    }

    public function test_a_booking_holds_the_unit_with_an_expiry_and_two_customers_cannot_hold_one_unit(): void
    {
        $unit = $this->unit();
        $a = $this->lead();
        $b = $this->lead();

        $booking = $this->steps($a, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid, 'hold_days' => 3])->assertCreated()->json('data.step');
        $this->assertSame('reserved', $unit->refresh()->status);
        $this->assertNotNull($booking['valid_until']);
        $this->assertSame(['confirm', 'extend', 'cancel'], $booking['moves']);

        $this->steps($b, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid])->assertStatus(422)->assertJsonValidationErrors('property_id');

        // Asking twice is still booking once.
        $again = $this->steps($a, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid])->assertCreated()->json('data.step');
        $this->assertSame($booking['id'], $again['id']);
    }

    public function test_a_hold_can_be_extended_a_few_times_and_lapses_on_its_own_returning_the_unit(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();
        $booking = $this->steps($lead, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid, 'hold_days' => 1])->assertCreated()->json('data.step');
        $before = Reservation::first()->expires_at;

        $this->steps($lead, 'post', ['decision' => 'extend', 'days' => 5], "/{$booking['id']}/decide")->assertOk();
        $this->assertTrue(Reservation::first()->expires_at->greaterThan($before->copy()->addDays(4)));

        $this->steps($lead, 'post', ['decision' => 'extend', 'days' => 1], "/{$booking['id']}/decide")->assertOk();
        $this->steps($lead, 'post', ['decision' => 'extend', 'days' => 1], "/{$booking['id']}/decide")->assertOk();
        $this->steps($lead, 'post', ['decision' => 'extend', 'days' => 1], "/{$booking['id']}/decide")->assertStatus(422)->assertJsonValidationErrors('days');

        // The clock runs out: the sweep releases the unit, and the step says it ended instead of pretending to be open.
        Reservation::first()->forceFill(['expires_at' => now()->subHour()])->save();
        $this->assertSame(1, app(ReservationService::class)->expireDue());
        $this->assertSame('available', $unit->refresh()->status);
        $this->steps($lead, 'post', ['decision' => 'confirm'], "/{$booking['id']}/decide")->assertStatus(422);
        $this->assertSame('cancelled', DealStep::where('uuid', $booking['id'])->value('status'));
    }

    public function test_cancelling_a_booking_needs_a_reason_and_frees_the_unit(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();
        $booking = $this->steps($lead, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid])->assertCreated()->json('data.step');

        $this->steps($lead, 'post', ['decision' => 'cancel'], "/{$booking['id']}/decide")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->steps($lead, 'post', ['decision' => 'cancel', 'reason' => 'غيّر رأيه'], "/{$booking['id']}/decide")->assertOk();

        $this->assertSame('available', $unit->refresh()->status);
        $this->assertSame('cancelled', DealStep::where('uuid', $booking['id'])->value('status'));
    }

    public function test_the_sale_closes_only_from_a_confirmed_booking_at_a_typed_figure_and_writes_confirmed_revenue(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();
        $offer = $this->steps($lead, 'post', ['kind' => 'offer', 'property_id' => $unit->uuid, 'amount' => 780000])->assertCreated()->json('data.step');
        $this->steps($lead, 'post', ['decision' => 'accept'], "/{$offer['id']}/decide")->assertOk();

        // The booking takes the unit and the figure from the accepted offer.
        $booking = $this->steps($lead, 'post', ['kind' => 'booking'])->assertCreated()->json('data.step');
        $this->assertSame(780000.0, (float) $booking['amount']);

        // Not confirmed yet: no sale, no revenue.
        $this->steps($lead, 'post', ['decision' => 'close', 'deal_value' => 780000], "/{$booking['id']}/decide")->assertStatus(422);
        $this->assertSame(0, DealEntry::count());

        $this->steps($lead, 'post', ['decision' => 'confirm'], "/{$booking['id']}/decide")->assertOk();
        $this->assertNull(Reservation::first()->expires_at);
        $this->assertSame(0, DealEntry::count(), 'a confirmed booking is still not revenue');

        // The figure is mandatory: the unit's list price is never assumed.
        $this->steps($lead, 'post', ['decision' => 'close'], "/{$booking['id']}/decide")->assertStatus(422)->assertJsonValidationErrors('deal_value');
        $this->steps($lead, 'post', ['decision' => 'close', 'deal_value' => 765000], "/{$booking['id']}/decide")->assertOk();

        $this->assertSame('won', $lead->refresh()->status->value);
        $this->assertSame('sold', $unit->refresh()->status);
        $entry = DealEntry::first();
        $this->assertSame('revenue', $entry->kind);
        $this->assertSame(76_500_000, $entry->amount_minor);
        $this->assertSame($lead->id, $entry->lead_id);
        $this->assertSame(['offer', 'booking', 'closing'], DealStep::orderBy('id')->pluck('kind')->all());
    }

    public function test_losing_the_deal_needs_a_lost_reason_and_releases_everything_held(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();
        $this->steps($lead, 'post', ['kind' => 'offer', 'property_id' => $unit->uuid])->assertCreated();
        $booking = $this->steps($lead, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid])->assertCreated()->json('data.step');
        $this->steps($lead, 'post', ['decision' => 'confirm'], "/{$booking['id']}/decide")->assertOk();

        $this->steps($lead, 'post', ['kind' => 'lost'])->assertStatus(422)->assertJsonValidationErrors('lost_reason_id');

        $reason = $this->asTenant($this->t['tenant'], fn () => LostReason::firstOrCreate(['key' => 'price'], ['label' => 'السعر', 'is_active' => true]));
        $this->steps($lead, 'post', ['kind' => 'lost', 'lost_reason_id' => $reason->uuid])->assertOk();

        $this->assertSame('lost', $lead->refresh()->status->value);
        $this->assertSame($reason->id, $lead->lost_reason_id);
        $this->assertSame('available', $unit->refresh()->status);
        $this->assertSame([], DealStep::whereIn('status', ['open', 'accepted'])->pluck('kind')->all());
    }

    public function test_revenue_is_confirmed_only_for_a_won_customer_and_only_by_who_may_see_money(): void
    {
        $lead = $this->lead();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 500000])->assertStatus(422);

        $lead->forceFill(['status' => 'won', 'won_at' => now()])->saveQuietly();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 500000])->assertCreated();
        // Confirming again corrects the figure, it does not add a second sale.
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 510000])->assertCreated();
        $this->assertSame(1, DealEntry::where('kind', 'revenue')->count());
        $this->assertSame(51_000_000, DealEntry::first()->amount_minor);

        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $this->actingAs($rep)->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 1])->assertForbidden();
    }

    public function test_confirmed_cost_and_revenue_feed_the_real_estate_report_and_absent_is_null_not_zero(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();
        $q = '?days=30&project_id='.$this->project->uuid;

        $empty = $this->actingAs($this->t['admin'])->getJson('/api/v1/reports/real-estate'.$q)->assertOk()->json('data.real_estate.confirmed');
        $this->assertNull($empty['cost']['total']);
        $this->assertSame('no_entries', $empty['cost']['reason']);
        $this->assertNull($empty['revenue']['total']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 12000, 'occurred_on' => now()->toDateString(), 'label' => 'تصوير'])->assertCreated();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 8000, 'occurred_on' => now()->toDateString()])->assertCreated();
        // A future day is not a confirmed cost.
        $this->actingAs($this->t['admin'])->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->addDays(3)->toDateString()])->assertStatus(422);

        $booking = $this->steps($lead, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid])->json('data.step');
        $this->steps($lead, 'post', ['decision' => 'confirm'], "/{$booking['id']}/decide");
        $this->steps($lead, 'post', ['decision' => 'close', 'deal_value' => 700000], "/{$booking['id']}/decide")->assertOk();

        $report = $this->actingAs($this->t['admin'])->getJson('/api/v1/reports/real-estate'.$q)->assertOk()->json('data.real_estate');
        $this->assertEquals(20000.0, $report['confirmed']['cost']['total']);
        $this->assertEquals(700000.0, $report['confirmed']['revenue']['total']);
        $this->assertSame(2, $report['confirmed']['cost']['entries']);
        // One sale reached the end of the funnel: the cost of that sale is the whole confirmed cost.
        $this->assertEquals(20000.0, $report['confirmed']['cost']['per']['sale']);
        $this->assertSame(['visit_booked', 'visit_done', 'reservation', 'sale'], array_keys($report['confirmed']['cost']['per']));

        $opportunity = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->assertOk()->json('data.opportunity');
        $this->assertSame(['booking', 'closing'], array_column($opportunity['steps'], 'kind'));
        $this->assertEquals(700000.0, $opportunity['confirmed_revenue']['amount']);
    }

    public function test_a_rep_without_the_money_permissions_gets_no_confirmed_figures(): void
    {
        $this->actingAs($this->t['admin'])->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 5000, 'occurred_on' => now()->toDateString()])->assertCreated();
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));

        $this->actingAs($rep)->getJson("/api/v1/projects/{$this->project->uuid}/cost-entries")->assertForbidden();
        $this->actingAs($rep)->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->toDateString()])->assertForbidden();
    }

    public function test_the_real_estate_report_is_a_ready_template_with_a_live_link_and_a_saved_snapshot(): void
    {
        $options = $this->actingAs($this->t['admin'])->getJson('/api/v1/report-shares')->assertOk()->json('data');
        $this->assertContains('real_estate', array_column($options['presets'], 'key'));
        $template = collect($options['templates'])->firstWhere('key', 'real_estate');
        $this->assertTrue($template['sections']['real_estate']);
        $this->assertTrue($template['sections']['funnel']);

        $live = $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', ['preset' => 'real_estate', 'name' => 'تقرير المالك', 'project_id' => $this->project->uuid])->assertCreated()->json('data.share');
        $this->assertSame('live', $live['kind']);

        $snapshot = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$live['id']}/snapshot")->assertCreated()->json('data.share');
        $this->assertSame('snapshot', $snapshot['kind']);

        $preview = $this->actingAs($this->t['admin'])->getJson("/api/v1/report-shares/{$snapshot['id']}/preview")->assertOk()->json('data');
        $this->assertArrayHasKey('real_estate', $preview);
        $this->assertArrayHasKey('confirmed', $preview['real_estate']);
        $this->assertSame('real_estate', $preview['report']['template']);
    }

    public function test_the_calendar_summary_counts_a_window_and_refuses_a_year(): void
    {
        $lead = $this->lead();
        $at = now()->addDays(2)->setTime(10, 0);
        $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => $at->toIso8601String(), 'override_conflicts' => true])->assertCreated();

        $rows = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments/calendar?from='.now()->toDateString().'&to='.now()->addDays(10)->toDateString())->assertOk()->json('data.visits');
        $this->assertCount(1, $rows);
        $this->assertSame('confirmed', $rows[0]['status']);
        $this->assertArrayNotHasKey('lead', $rows[0]);

        $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments/calendar?from='.now()->toDateString().'&to='.now()->addDays(200)->toDateString())->assertStatus(422);
    }

    public function test_another_workspace_cannot_see_or_decide_these_steps_entries_or_visits(): void
    {
        $unit = $this->unit();
        $lead = $this->lead();
        $booking = $this->steps($lead, 'post', ['kind' => 'booking', 'property_id' => $unit->uuid])->json('data.step');
        $this->steps($lead, 'post', ['decision' => 'confirm'], "/{$booking['id']}/decide");
        $this->steps($lead, 'post', ['decision' => 'close', 'deal_value' => 650000], "/{$booking['id']}/decide")->assertOk();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 3000, 'occurred_on' => now()->toDateString()])->assertCreated();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $this->lead()->uuid, 'scheduled_at' => now()->addDays(2)->toIso8601String(), 'override_conflicts' => true])->assertCreated();

        $other = $this->provisionTenant('Other Closing Co');
        $this->asTenant($other['tenant'], fn () => Project::create(['name' => 'ثاني', 'sales_template' => 'real_estate']));

        // The other workspace's admin, holding the exact uuids, finds nothing.
        $this->actingAs($other['admin'])->getJson("/api/v1/leads/{$lead->uuid}/deal-steps")->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/leads/{$lead->uuid}/deal-steps", ['kind' => 'offer'])->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/leads/{$lead->uuid}/deal-steps/{$booking['id']}/decide", ['decision' => 'cancel', 'reason' => 'x'])->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 1])->assertNotFound();
        $this->actingAs($other['admin'])->getJson("/api/v1/projects/{$this->project->uuid}/cost-entries")->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/projects/{$this->project->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->toDateString()])->assertNotFound();

        // And the money the first workspace confirmed is not in the other's report.
        $report = $this->actingAs($other['admin'])->getJson('/api/v1/reports/real-estate?days=30')->assertOk()->json('data.real_estate');
        $this->assertNull($report['confirmed']['cost']['total']);
        $this->assertNull($report['confirmed']['revenue']['total']);
        $this->assertSame(0, $report['funnel']['leads']);

        $calendar = $this->actingAs($other['admin'])->getJson('/api/v1/appointments/calendar?from='.now()->toDateString().'&to='.now()->addDays(10)->toDateString())->assertOk()->json('data.visits');
        $this->assertSame([], $calendar);

        $this->assertSame(0, $this->asTenant($other['tenant'], fn () => DealStep::count() + DealEntry::count() + Appointment::count()));
    }
}
