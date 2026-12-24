<?php

namespace Tests\Feature;

use App\Domain\RealEstate\RealEstateReport;
use App\Domain\Sales\SalesFilters;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Project;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Spec §13, "real estate": an inbound opportunity is qualified, a visit is booked and done, a unit is
 * reserved and the sale is confirmed. Revenue exists only at the confirmed sale, and the report and the
 * customer's own page agree at every step.
 */
class RealEstateAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    private Property $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Journey Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس', 'sales_template' => 'real_estate']));
        $this->unit = $this->asTenant($this->t['tenant'], fn () => Property::create(['project_id' => $this->project->id, 'code' => 'A-12', 'property_type' => 'apartment', 'unit_type' => '3BR', 'price_minor' => 90_000_000]));
    }

    private function api()
    {
        return $this->actingAs($this->t['admin']);
    }

    private function report(array $query = []): array
    {
        return $this->api()->getJson('/api/v1/reports/real-estate?'.http_build_query(array_merge(['days' => 7], $query)))->assertOk()->json('data.real_estate');
    }

    public function test_inbound_to_confirmed_deal_with_revenue_only_at_the_close(): void
    {
        // Inbound.
        $lead = $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'platform' => 'meta',
            'status' => 'new', 'assigned_to' => $this->t['admin']->id, 'interested_property_id' => $this->unit->id,
        ]));
        $r = $this->report();
        $this->assertSame(1, $r['funnel']['leads']);
        $this->assertSame(0, $r['funnel']['visit']);
        $this->assertNull($r['money']['revenue']);

        // Qualified.
        $this->api()->patchJson("/api/v1/leads/{$lead->uuid}/qualification", ['purchase_timeline' => 'within_month', 'financing_status' => 'approved', 'budget_max' => 950000, 'transaction_type' => 'buy'])->assertOk();
        $this->assertSame('high', $this->api()->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->json('data.opportunity.priority.level'));

        // A visit is booked: booked is counted, "done" is not.
        $visit = $this->api()->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'property_id' => $this->unit->uuid])->assertCreated()->json('data.appointment.id');
        $r = $this->report();
        $this->assertSame(1, $r['funnel']['appointment']);
        $this->assertSame(0, $r['funnel']['visit']);

        // The visit is done.
        $this->api()->postJson("/api/v1/appointments/{$visit}/transition", ['to' => 'completed'])->assertOk();
        $this->api()->postJson("/api/v1/appointments/{$visit}/outcome", ['outcome' => 'interested'])->assertOk();
        $r = $this->report();
        $this->assertSame(1, $r['funnel']['visit']);
        $this->assertSame(0, $r['funnel']['reservation']);
        $this->assertNull($r['money']['revenue']);

        // Reserved with a deposit: a promise, not revenue.
        $reservation = $this->api()->postJson('/api/v1/reservations', ['lead_id' => $lead->uuid, 'property_id' => $this->unit->uuid, 'amount' => 5000])->assertCreated()->json('data.reservation.id');
        $r = $this->report();
        $this->assertSame(1, $r['funnel']['reservation']);
        $this->assertSame(0, $r['funnel']['won']);
        $this->assertSame(5000.0, (float) $r['money']['reserved_value']);
        $this->assertNull($r['money']['revenue']);
        $value = $this->api()->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->json('data.opportunity.value');
        $this->assertSame(5000, (int) $value['reserved']);
        $this->assertNull($value['realised']);
        $this->assertSame('reserved', $this->asTenant($this->t['tenant'], fn () => $this->unit->fresh()->status));

        // Confirmed, then sold at the agreed figure.
        $this->api()->postJson("/api/v1/reservations/{$reservation}/confirm")->assertOk();
        $this->assertNull($this->report()['money']['revenue']);
        $this->api()->postJson("/api/v1/reservations/{$reservation}/convert", ['deal_value' => 850000])->assertOk();

        $r = $this->report();
        $this->assertSame(1, $r['funnel']['won']);
        $this->assertSame(850000.0, (float) $r['money']['revenue']);
        $this->assertNull($r['money']['reserved_value']);          // nothing is held any more
        $this->assertSame(1, $r['money']['reservations']['converted']);
        $this->assertSame('3BR', $r['unit_types'][0]['unit_type']);
        $this->assertSame(1, $r['unit_types'][0]['sales']);
        $this->assertSame(850000.0, (float) $r['projects'][0]['revenue']);

        $o = $this->api()->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->json('data.opportunity');
        $this->assertSame(850000, (int) $o['value']['realised']);
        $this->assertSame('sold', $this->asTenant($this->t['tenant'], fn () => $this->unit->fresh()->status));
        $this->assertNotNull(array_column($o['milestones'], null, 'key')['closed']['at']);

        // The sold unit is never a candidate again.
        $other = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'آخر', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'status' => 'new', 'assigned_to' => $this->t['admin']->id, 'preferred_property_type' => 'شقة']));
        $this->assertSame([], $this->api()->getJson("/api/v1/leads/{$other->uuid}/opportunity")->json('data.opportunity.candidates'));
    }

    public function test_cost_of_a_step_needs_spend_and_events_and_is_never_a_zero(): void
    {
        $funnel = ['appointment' => 4, 'visit' => 0, 'reservation' => 2, 'won' => 1];

        $this->assertSame(['value' => 250.0, 'reason' => null], RealEstateReport::costs($funnel, 1000.0)['visit_booked']);
        $this->assertSame(['value' => null, 'reason' => 'no_events'], RealEstateReport::costs($funnel, 1000.0)['visit_done']);
        $this->assertSame(['value' => 1000.0, 'reason' => null], RealEstateReport::costs($funnel, 1000.0)['sale']);
        $this->assertSame('no_spend', RealEstateReport::costs($funnel, null)['sale']['reason']);
        $this->assertSame('no_spend', RealEstateReport::costs($funnel, 0.0)['reservation']['reason']);
    }

    public function test_money_is_withheld_where_the_viewer_may_not_see_it(): void
    {
        $lead = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665514'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'status' => 'won', 'deal_value_minor' => 50_000_000, 'won_at' => now(), 'assigned_to' => $this->t['admin']->id]));
        $filters = new SalesFilters(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay(), null, null, [], null, $this->t['admin']);

        $shown = $this->asTenant($this->t['tenant'], fn () => RealEstateReport::build($filters, 100.0, true, true));
        $hidden = $this->asTenant($this->t['tenant'], fn () => RealEstateReport::build($filters, null, false, false));

        $this->assertSame(500000.0, (float) $shown['money']['revenue']);
        $this->assertNull($hidden['money']['revenue']);
        $this->assertNull($hidden['costs']);
        $this->assertNull($hidden['projects'][0]['revenue']);
        $this->assertSame(1, $hidden['money']['sales']);
        $this->assertSame($lead->id > 0, true);
    }

    public function test_stage_durations_and_stalled_customers_come_from_the_log(): void
    {
        $tenant = $this->t['tenant'];
        $lead = $this->asTenant($tenant, fn () => Lead::create(['full_name' => 'ت', 'phone_normalized' => '+9665515'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'status' => 'qualified', 'assigned_to' => $this->t['admin']->id]));
        $this->asTenant($tenant, function () use ($lead) {
            $lead->forceFill(['created_at' => now()->subDays(10), 'stage_entered_at' => now()->subDays(9)])->saveQuietly();
            foreach ([['new', 'contacted', 9], ['contacted', 'qualified', 6]] as [$from, $to, $daysAgo]) {
                $a = LeadActivity::create(['lead_id' => $lead->id, 'type' => 'status_changed', 'meta' => ['from' => $from, 'to' => $to]]);
                $a->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
            }
        });

        $r = $this->report(['days' => 30]);
        $days = array_column($r['stage_days'], 'median_days', 'stage');
        $this->assertEqualsWithDelta(1.0, $days['new'], 0.1);        // 10 days ago → 9 days ago
        $this->assertEqualsWithDelta(3.0, $days['contacted'], 0.1);  // 9 → 6
        $stalled = array_column($r['stalled'], null, 'stage')['qualified'];
        $this->assertSame(1, $stalled['stalled']);

        // A longer limit than the time spent: not stalled.
        $this->assertSame(0, array_column($this->report(['days' => 30, 'stall_days' => 30])['stalled'], null, 'stage')['qualified']['stalled']);
    }

    public function test_another_workspace_sees_none_of_this_report(): void
    {
        $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'أ', 'phone_normalized' => '+9665516'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'status' => 'won', 'deal_value_minor' => 1_000_000, 'won_at' => now(), 'assigned_to' => $this->t['admin']->id]));
        $b = $this->provisionTenant('Other Co');

        $mine = $this->api()->getJson('/api/v1/reports/real-estate?days=7')->json('data.real_estate');
        $this->assertSame(1, $mine['funnel']['leads']);

        $theirs = $this->actingAs($b['admin'])->getJson('/api/v1/reports/real-estate?days=7')->assertOk()->json('data.real_estate');
        $this->assertSame(0, $theirs['funnel']['leads']);
        $this->assertSame([], $theirs['projects']);
        $this->assertNull($theirs['money']['revenue']);
        $this->actingAs($b['admin'])->getJson("/api/v1/reports/real-estate?project_id={$this->project->uuid}")->assertNotFound();
    }

    public function test_a_live_report_carries_the_real_estate_section_and_withholds_money(): void
    {
        $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'project_id' => $this->project->id, 'platform' => 'meta',
            'status' => 'won', 'assigned_to' => $this->t['admin']->id, 'deal_value_minor' => 90_000_000,
        ]));

        $share = $this->api()->postJson('/api/v1/report-shares', ['name' => 'عقار', 'template' => 'client', 'sections' => ['real_estate' => true]])->assertCreated()->json('data.share');
        $data = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');

        $this->assertContains('real_estate', $data['sections']);
        $this->assertSame(1, $data['real_estate']['funnel']['leads']);
        $this->assertSame(1, $data['real_estate']['money']['sales']);
        foreach (['"revenue"', '"reserved_value"', '"avg_deal"'] as $money) {
            $this->assertStringNotContainsString($money, json_encode($data), "{$money} must not be in a report with no revenue section");
        }

        $with = $this->api()->postJson('/api/v1/report-shares', ['name' => 'عقار ٢', 'template' => 'client', 'sections' => ['real_estate' => true, 'kpi_revenue' => true]])->assertCreated()->json('data.share');
        $this->assertSame(900000.0, (float) $this->getJson('/api/v1/shared/reports/'.basename($with['url']))->assertOk()->json('data.real_estate.money.revenue'));
    }
}
