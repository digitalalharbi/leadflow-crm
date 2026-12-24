<?php

namespace Tests\Feature;

use App\Domain\Analytics\DecisionMetrics;
use App\Domain\Reports\ReportTemplates;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The decision metrics: one definition, three kinds of number, absent is never zero.
 *
 * Tenant isolation: test_another_workspaces_leads_never_count_and_its_project_is_a_404 seeds a second workspace full of
 * contacted, qualified, won leads and asserts none of it moves a figure of the first, and that its project answers 404.
 */
class DecisionMetricsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Decide A');
        $this->b = $this->provisionTenant('Decide B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $attributes) {
            // Created plain, then the history written quietly: whatever a creation hook stamps or resets (the CI queue
            // runs jobs inline) must not decide what a test says about attempts.
            $lead = (new Lead)->forceFill(array_merge([
                'full_name' => 'عميل '.random_int(100, 999),
                'phone_normalized' => '+9665'.random_int(10000000, 99999999),
                'status' => 'new',
                'platform' => 'meta',
                'assigned_to' => $t['admin']->id,
            ], $attributes));
            $lead->save();
            $lead->forceFill(array_merge(['created_at' => now()->subDays(3)], $attributes))->saveQuietly();

            return $lead->fresh();
        });
    }

    /** A hundred-lead promise scaled to ten: 10 arrive, 3 are tried, 2 of those answer. */
    private function seedTen(array $t): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->lead($t);
        }
        // A person's attempt and reach are their own clocks (`first_attempt_at`, `first_reached_at`), which is what
        // LeadCounters counts; the status and `first_contact_at` alone are not a person's attempt.
        $tried = ['first_contact_at' => now()->subDays(2), 'first_attempt_at' => now()->subDays(2)];
        $answered = $tried + ['first_response_at' => now()->subDays(2), 'first_reached_at' => now()->subDays(2)];
        $this->lead($t, ['status' => 'contacted'] + $tried);
        $this->lead($t, ['status' => 'replied'] + $answered);
        $this->lead($t, ['status' => 'qualified', 'qualification_status' => 'qualified'] + $answered);
    }

    private function board(string $surface, array $query = [], ?array $as = null)
    {
        return $this->actingAs(($as ?? $this->a)['admin'])->getJson("/api/v1/reports/decision/{$surface}?".http_build_query($query));
    }

    public function test_coverage_is_attempts_over_eligible_not_a_flattering_hundred(): void
    {
        $this->seedTen($this->a);

        $data = $this->board('command')->assertOk()->json('data');

        $this->assertSame(10, $data['counts']['eligible']);
        $this->assertSame(3, $data['counts']['attempted']);
        $this->assertSame(7, $data['counts']['unattempted']);
        $this->assertEquals(30.0, $data['metrics']['attempt_coverage']['value']);
        $this->assertEquals(20.0, $data['metrics']['contact_rate']['value']);
        $this->assertEquals(10.0, $data['metrics']['qualification_rate']['value']);
        $this->assertSame('evidence', $data['meta']['model']);
    }

    public function test_no_denominator_is_a_dash_with_a_reason_and_a_real_zero_is_zero(): void
    {
        $empty = DecisionMetrics::metrics(array_fill_keys(array_keys(DecisionMetrics::countSql()), 0), null);
        $this->assertNull($empty['attempt_coverage']['value']);
        $this->assertSame('no_denominator', $empty['attempt_coverage']['reason']);

        $c = array_fill_keys(array_keys(DecisionMetrics::countSql()), 0);
        $c['eligible'] = 40;
        $zero = DecisionMetrics::metrics($c, null);
        $this->assertSame(0.0, $zero['attempt_coverage']['value']);
        $this->assertNull($zero['attempt_coverage']['reason']);
    }

    public function test_costs_need_spend_and_one_currency_and_roas_needs_a_recorded_value(): void
    {
        $c = array_fill_keys(array_keys(DecisionMetrics::countSql()), 0);
        $c['eligible'] = 10;
        $c['qualified'] = 4;
        $c['won'] = 2;

        $none = DecisionMetrics::metrics($c, null);
        $this->assertNull($none['cpl']['value']);
        $this->assertSame('no_spend', $none['cpl']['reason']);
        $this->assertSame('no_spend', $none['roas']['reason']);
        $this->assertSame('mixed_currency', DecisionMetrics::metrics($c, 500.0, true)['cpl']['reason']);

        $paid = DecisionMetrics::metrics($c, 500.0);
        $this->assertSame(50.0, $paid['cpl']['value']);
        $this->assertSame(125.0, $paid['cost_per_qualified']['value']);
        $this->assertSame(250.0, $paid['cost_per_sale']['value']);
        $this->assertSame('no_denominator', $paid['cost_per_visit']['reason']);
        // Credited wins with no value recorded: unknown, not zero.
        $c['won_credited'] = 2;
        $this->assertSame('revenue_not_recorded', DecisionMetrics::metrics($c, 500.0)['roas']['reason']);
        // Valued: confirmed revenue over matched spend.
        $c['won_valued'] = 2;
        $c['revenue_minor'] = 150000;
        $this->assertSame(3.0, DecisionMetrics::metrics($c, 500.0)['roas']['value']);
        // No credited win at all is a real zero.
        $c['won_credited'] = 0;
        $c['won_valued'] = 0;
        $c['revenue_minor'] = 0;
        $this->assertSame(0.0, DecisionMetrics::metrics($c, 500.0)['roas']['value']);
    }

    public function test_money_is_absent_from_the_response_when_the_viewer_may_not_have_it(): void
    {
        $c = array_fill_keys(array_keys(DecisionMetrics::countSql()), 0);
        $c['eligible'] = 5;
        $out = DecisionMetrics::shape($c, 100.0, false, false, false);

        foreach (['cpl', 'cost_per_sale', 'roas'] as $key) {
            $this->assertArrayNotHasKey($key, $out['metrics']);
        }
        $this->assertArrayNotHasKey('spend', $out);
        $this->assertArrayNotHasKey('revenue', $out);
        $this->assertArrayHasKey('attempt_coverage', $out['metrics']);
    }

    public function test_imported_history_is_not_eligible(): void
    {
        $this->seedTen($this->a);
        $this->lead($this->a, ['status' => 'won', 'history_imported_at' => now()]);

        $data = $this->board('command')->json('data');

        $this->assertSame(11, $data['counts']['accepted']);
        $this->assertSame(10, $data['counts']['eligible']);
        $this->assertSame(0, $data['counts']['won']);
    }

    public function test_attribution_coverage_counts_evidence_and_names_the_gap(): void
    {
        $this->lead($this->a, ['campaign_name' => 'حملة']);
        $this->lead($this->a, ['platform' => 'landing_page']);
        $this->lead($this->a, []);
        $this->lead($this->a, []);

        $data = $this->board('command')->json('data');

        $this->assertEquals(50.0, $data['metrics']['attribution_coverage']['value']);
        $this->assertSame(2, $data['counts']['unattributed']);
        $this->assertSame(2, $data['origins']['paid_missing']);
    }

    public function test_every_level_of_the_drill_down_adds_up_to_the_total(): void
    {
        $this->seedTen($this->a);
        $this->lead($this->a, ['platform' => 'tiktok', 'campaign_name' => 'A', 'ad_id' => 'ad1']);
        $this->lead($this->a, ['platform' => 'tiktok', 'campaign_name' => 'B', 'ad_id' => 'ad1']);
        $this->lead($this->a, ['platform' => 'meta', 'campaign_name' => 'A']);

        foreach (DecisionMetrics::LEVELS as $level) {
            $data = $this->board('marketing', ['level' => $level])->assertOk()->json('data');
            $this->assertSame($data['counts']['eligible'], array_sum(array_column(array_column($data['rows'], 'counts'), 'eligible')), "level {$level} double counts or drops a lead");
        }
    }

    public function test_whatsapp_clicks_are_not_messages_and_messages_are_unavailable_until_connected(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            foreach (range(1, 15) as $i) {
                TrackingEvent::query()->create(['event_type' => 'whatsapp_click', 'occurred_at' => now()->subDay(), 'visitor_id' => 'v'.$i, 'dedupe_key' => 'k'.$i]);
            }
        });

        $w = $this->board('whatsapp')->assertOk()->json('data.whatsapp');

        $this->assertSame(15, $w['clicks']);
        $this->assertFalse($w['connected']);
        $this->assertNull($w['inbound_messages']);
        $this->assertSame('not_connected', $w['unavailable']);
    }

    public function test_another_workspaces_leads_never_count_and_its_project_is_a_404(): void
    {
        $this->seedTen($this->a);
        $this->seedTen($this->b);
        $this->seedTen($this->b);
        $foreign = $this->asTenant($this->b['tenant'], fn () => Project::create(['name' => 'مشروع ب']));

        $this->assertSame(10, $this->board('command')->json('data.counts.eligible'));
        $this->board('command', ['project_id' => $foreign->uuid])->assertNotFound();
        $this->board('team')->assertOk();
    }

    public function test_the_report_registry_carries_the_decision_section(): void
    {
        $this->assertArrayHasKey('decision_metrics', ReportTemplates::components());
        $this->assertNotEmpty(ReportTemplates::components()['decision_metrics']['metrics']);
    }
}
