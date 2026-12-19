<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationCentre;
use App\Domain\Digest\DigestComposer;
use App\Domain\Reports\ReportTemplates;
use App\Domain\Sales\SalesFilters;
use App\Domain\Sales\SalesIntelligence;
use App\Enums\ActivityType;
use App\Enums\Role;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Campaign;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LostReason;
use App\Models\MetricSnapshot;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sales intelligence: one calculation path under one filter set, shown the same on analytics, in a live report, in a
 * saved (frozen) report and in the e-mailed summaries.
 *
 * Tenant isolation: test_another_workspaces_leads_actions_and_reasons_never_count seeds a second workspace full of
 * qualifying leads, automation actions and a lost reason, and asserts none of it moves a figure of the first, and that
 * a project or person of the other workspace answers 404 on the analytics endpoint.
 */
class SalesIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Intel A');
        $this->b = $this->provisionTenant('Intel B');
        config(['platform.manual_action_minutes' => ['assign' => 2, 'send_whatsapp' => 3]]);
    }

    private function lead(array $t, array $attributes = [], int $createdDaysAgo = 5): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $attributes, $createdDaysAgo) {
            $created = now()->subDays($createdDaysAgo);
            $lead = (new Lead)->forceFill(array_merge([
                'full_name' => 'عميل '.random_int(100, 999),
                'phone_normalized' => '+9665'.random_int(10000000, 99999999),
                'status' => 'contacted',
                'platform' => 'meta',
                'first_contact_at' => $created->copy()->addMinutes(30),
                'assigned_to' => $t['admin']->id,
            ], $attributes));
            $lead->save();
            $lead->forceFill(['created_at' => $created])->saveQuietly();

            return $lead->fresh();
        });
    }

    /** One workspace with every awkward case: speed, cycle, imported history, a lost lead with its reason. */
    private function seedLeads(array $t): array
    {
        $reason = $this->asTenant($t['tenant'], fn () => LostReason::create(['key' => 'price', 'label' => 'السعر']));
        $created = now()->subDays(5);

        return [
            // Answered in 10 minutes, won in 4 days, worth 1,000.
            'won' => $this->lead($t, ['status' => 'won', 'first_contact_at' => $created->copy()->addMinutes(10), 'won_at' => $created->copy()->addDays(4), 'deal_value_minor' => 100_000, 'score' => 80]),
            // Answered in 30 minutes.
            'warm' => $this->lead($t, ['interest_level' => 'interested', 'qualification_status' => 'qualified', 'score' => 40]),
            // Never contacted, never scored.
            'new' => $this->lead($t, ['status' => 'new', 'first_contact_at' => null]),
            // Imported history: "arrived" days ago, contacted a "year" later in the table's terms — must not touch speed or cycle.
            'history' => $this->lead($t, ['status' => 'won', 'history_imported_at' => now(), 'first_contact_at' => $created->copy()->addMinutes(9000), 'won_at' => $created->copy()->addDays(300), 'deal_value_minor' => 50_000]),
            'lost' => $this->lead($t, ['status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $reason->id]),
        ];
    }

    private function filters(array $t, array $extra = []): SalesFilters
    {
        return new SalesFilters(
            CarbonImmutable::now()->subDays(29)->startOfDay(), CarbonImmutable::now()->endOfDay(),
            $extra['project'] ?? null, null, $extra['platforms'] ?? [], $extra['owner'] ?? null, $extra['viewer'] ?? null,
        );
    }

    private function figures(array $t, ?float $spend, bool $costs, bool $earnings, array $extra = []): array
    {
        return $this->asTenant($t['tenant'], fn () => SalesIntelligence::figures($this->filters($t, $extra)->cohort(), $spend, $costs, $earnings));
    }

    public function test_each_figure_has_its_stated_definition_and_imported_history_is_out_of_the_clocks(): void
    {
        $this->seedLeads($this->a);
        $f = $this->figures($this->a, 500.0, true, true);

        $this->assertSame(5, $f['leads']);
        $this->assertSame(2, $f['won'], 'imported history still counts as a won lead');
        $this->assertSame(60.0, $f['quality'] === null ? null : (float) $f['quality'], 'average of the leads that were scored: 80 and 40');
        $this->assertSame(40.0, $f['conversion_rate']);
        // Median of 10, 30 and 30 minutes; the imported lead (9,000 minutes) is not in it, and the never-contacted lead has none.
        $this->assertSame(30, $f['response_minutes']);
        // Only the live won lead: 4 days. The imported one (300 days) is not in it.
        $this->assertSame(4.0, $f['cycle_days']);
        $this->assertSame(100.0, $f['cpl']);
        $this->assertSame(1500.0, $f['revenue']);
        $this->assertSame(750.0, $f['avg_deal']);
    }

    public function test_absent_data_is_null_never_zero_and_money_is_not_in_the_result_unless_allowed(): void
    {
        $this->asTenant($this->a['tenant'], fn () => null);
        // A workspace with leads that were never contacted, never won and never scored.
        $this->lead($this->a, ['status' => 'new', 'first_contact_at' => null]);
        $empty = $this->figures($this->a, null, true, true);

        foreach (['quality', 'response_minutes', 'cycle_days', 'cpl', 'cost_per_opportunity', 'revenue', 'avg_deal'] as $key) {
            $this->assertNull($empty[$key], "{$key} is unknown, not zero");
        }
        $this->assertSame(0.0, (float) $empty['conversion_rate'], 'a real zero: leads arrived and none was won');

        // Spend of exactly zero is "nobody recorded it", not "it was free".
        $this->assertNull($this->figures($this->a, 0.0, true, true)['cpl']);

        // No leads at all: every rate is a dash.
        $none = $this->figures($this->b, null, true, true);
        $this->assertNull($none['conversion_rate']);
        $this->assertNull($none['qualification_rate']);

        // The server withholds: the keys are absent, not null.
        $this->seedLeads($this->a);
        $plain = $this->figures($this->a, 500.0, false, false);
        foreach (array_merge(SalesIntelligence::COST_KEYS, SalesIntelligence::REVENUE_KEYS) as $money) {
            $this->assertArrayNotHasKey($money, $plain);
        }
        $costOnly = $this->figures($this->a, 500.0, true, false);
        $this->assertArrayHasKey('cpl', $costOnly);
        $this->assertArrayNotHasKey('revenue', $costOnly);
    }

    public function test_the_breakdown_rows_add_up_to_the_headline_and_a_person_has_no_cost(): void
    {
        $other = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->seedLeads($this->a);
        $this->lead($this->a, ['platform' => 'tiktok', 'assigned_to' => $other->id, 'campaign_name' => 'حملة س']);

        $this->asTenant($this->a['tenant'], function () use ($other) {
            $cohort = $this->filters($this->a)->cohort();
            $head = SalesIntelligence::figures($cohort, 600.0, true, true);

            foreach (['platform' => ['meta' => 200.0, 'tiktok' => 100.0], 'campaign' => ['tiktok|حملة س' => 100.0], 'rep' => []] as $by => $spend) {
                $rows = SalesIntelligence::breakdown($cohort, $by, $spend, true, true);
                $this->assertSame($head['leads'], array_sum(array_column($rows, 'leads')), "{$by} rows add up to every lead");
                $this->assertSame($head['won'], array_sum(array_column($rows, 'won')));
            }

            $byPlatform = collect(SalesIntelligence::breakdown($cohort, 'platform', ['meta' => 200.0, 'tiktok' => 100.0], true, true))->keyBy('key');
            $this->assertSame(100.0, $byPlatform['tiktok']['cpl']);
            $this->assertSame(40.0, $byPlatform['meta']['cpl'], '200 over the five meta leads');

            $reps = SalesIntelligence::breakdown($cohort, 'rep', ['meta' => 200.0], true, true);
            $this->assertNotEmpty($reps);
            foreach ($reps as $row) {
                $this->assertNull($row['cpl'], 'ad spend belongs to a campaign, never to a person');
            }
            $this->assertContains($other->name, array_column($reps, 'label'));
        });
    }

    public function test_loss_reasons_come_from_the_reason_the_rep_chose(): void
    {
        $this->seedLeads($this->a);
        $this->lead($this->a, ['status' => 'lost', 'lost_at' => now()]);

        $reasons = $this->asTenant($this->a['tenant'], fn () => SalesIntelligence::lossReasons($this->filters($this->a)->cohort()));

        $this->assertSame(2, $reasons['total']);
        $this->assertSame(['price', 'unspecified'], array_column($reasons['rows'], 'key'));
        $this->assertSame(50.0, $reasons['rows'][0]['share']);
    }

    public function test_automation_share_keeps_leads_events_and_tasks_apart(): void
    {
        $leads = $this->seedLeads($this->a);
        $this->asTenant($this->a['tenant'], function () use ($leads) {
            $log = fn (string $type, string $result, string $mode = AutomationRule::MODE_AUTO) => AutomationActionLog::create(['lead_id' => $leads['warm']->id, 'action_type' => $type, 'mode' => $mode, 'result' => $result, 'happened_at' => now()]);
            $log('assign', AutomationActionLog::COMPLETED);
            $log('send_whatsapp', AutomationActionLog::COMPLETED);
            $log('send_whatsapp', AutomationActionLog::RECOVERED);
            $log('assign', AutomationActionLog::FAILED);
            $log('assign', AutomationActionLog::COMPLETED, AutomationRule::MODE_MONITOR);
            // Older than the period: not this period's work.
            AutomationActionLog::create(['lead_id' => $leads['warm']->id, 'action_type' => 'assign', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()->subDays(60)]);

            foreach (range(1, 2) as $_) {
                LeadActivity::create(['lead_id' => $leads['warm']->id, 'user_id' => $this->a['admin']->id, 'type' => ActivityType::Called]);
            }
            // A person's own note is not "a human action" in this measure; neither is an automated activity with no person.
            LeadActivity::create(['lead_id' => $leads['warm']->id, 'user_id' => null, 'type' => ActivityType::Called]);

            // Two leads automation worked on; one of them was handed to a person. A third was handed over having never been reached.
            $leads['warm']->forceFill(['automation_state' => 'handed_off', 'needs_human_reason' => 'replied', 'handed_off_at' => now()])->saveQuietly();
            $leads['won']->forceFill(['automation_state' => 'nurturing'])->saveQuietly();
            $leads['new']->forceFill(['automation_state' => 'handed_off', 'needs_human_reason' => 'unreached', 'handed_off_at' => now()])->saveQuietly();

            FollowUp::create(['lead_id' => $leads['warm']->id, 'assigned_to' => $this->a['admin']->id, 'due_at' => now()->subHour(), 'status' => FollowUp::PENDING]);
        });

        $share = $this->asTenant($this->a['tenant'], fn () => SalesIntelligence::automationShare($this->filters($this->a)));

        $this->assertSame(['automated' => 2, 'human' => 2, 'failed' => 1, 'waiting_for_person' => 0], $share['events']);
        $this->assertSame(50.0, $share['share'], 'two automated actions against two by a person');
        $this->assertSame(['worked' => 2, 'handed_to_person' => 1], $share['leads'], 'people, not events; an unreached lead is not automation working');
        $this->assertSame(50.0, $share['takeover_rate']);
        $this->assertSame(['open' => 1, 'overdue' => 1], $share['tasks']);
        // 2 (assign) + 3 (whatsapp) + 3 (the recovered whatsapp) — the stated per-action minutes, an estimate.
        $this->assertSame(8, $share['estimated_minutes']);
        $this->assertTrue($share['estimate']);
        $this->assertSame(['assign' => 2, 'send_whatsapp' => 3], $share['assumption']);
    }

    public function test_the_automation_share_agrees_with_the_automation_centre_over_the_same_period(): void
    {
        $leads = $this->seedLeads($this->a);
        $this->asTenant($this->a['tenant'], function () use ($leads) {
            foreach ([['assign', 'completed'], ['send_whatsapp', 'completed'], ['send_whatsapp', 'recovered'], ['assign', 'failed']] as [$type, $result]) {
                AutomationActionLog::create(['lead_id' => $leads['warm']->id, 'action_type' => $type, 'mode' => 'auto', 'result' => $result, 'happened_at' => now()]);
            }
            LeadActivity::create(['lead_id' => $leads['warm']->id, 'user_id' => $this->a['admin']->id, 'type' => ActivityType::Called]);
        });

        [$mine, $centre] = $this->asTenant($this->a['tenant'], fn () => [
            SalesIntelligence::automationShare($this->filters($this->a)),
            app(AutomationCentre::class)->summary(30)['workload'],
        ]);

        $this->assertSame($centre['automated'], $mine['events']['automated']);
        $this->assertSame($centre['human'], $mine['events']['human']);
        $this->assertSame($centre['share'], (int) round($mine['share']));
        $this->assertSame($centre['estimated_minutes'], $mine['estimated_minutes']);
    }

    public function test_with_nothing_carried_out_there_is_no_time_saved_and_no_share(): void
    {
        $share = $this->asTenant($this->a['tenant'], fn () => SalesIntelligence::automationShare($this->filters($this->a)));

        $this->assertNull($share['share']);
        $this->assertNull($share['takeover_rate']);
        $this->assertNull($share['estimated_minutes']);
        $this->assertSame([], $share['assumption']);
    }

    public function test_the_filters_narrow_every_figure_and_the_actions_follow_the_leads(): void
    {
        $other = $this->makeUser($this->a['tenant'], Role::Sales);
        $leads = $this->seedLeads($this->a);
        $theirs = $this->lead($this->a, ['platform' => 'tiktok', 'assigned_to' => $other->id, 'status' => 'won', 'won_at' => now(), 'deal_value_minor' => 20_000]);
        $this->asTenant($this->a['tenant'], fn () => AutomationActionLog::create(['lead_id' => $theirs->id, 'action_type' => 'assign', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()]));
        $this->asTenant($this->a['tenant'], fn () => AutomationActionLog::create(['lead_id' => $leads['won']->id, 'action_type' => 'assign', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()]));

        $this->assertSame(1, $this->figures($this->a, null, false, false, ['platforms' => ['tiktok']])['leads']);
        $this->assertSame(1, $this->figures($this->a, null, false, false, ['owner' => $other->id])['leads']);
        $this->assertSame(5, $this->figures($this->a, null, false, false, ['owner' => $this->a['admin']->id])['leads']);

        $count = fn (array $extra) => $this->asTenant($this->a['tenant'], fn () => SalesIntelligence::automationShare($this->filters($this->a, $extra))['events']['automated']);
        $this->assertSame(2, $count([]));
        $this->assertSame(1, $count(['platforms' => ['tiktok']]));
        $this->assertSame(1, $count(['owner' => $other->id]));

        // Dates: a lead that arrived long ago is not in this period's figures.
        $this->lead($this->a, [], 90);
        $this->assertSame(6, $this->figures($this->a, null, false, false)['leads']);
    }

    public function test_another_workspaces_leads_actions_and_reasons_never_count(): void
    {
        $this->seedLeads($this->a);
        $before = $this->asTenant($this->a['tenant'], fn () => [
            SalesIntelligence::figures($this->filters($this->a)->cohort(), null, true, true),
            SalesIntelligence::lossReasons($this->filters($this->a)->cohort()),
            SalesIntelligence::automationShare($this->filters($this->a)),
        ]);

        $theirs = $this->seedLeads($this->b);
        $this->asTenant($this->b['tenant'], function () use ($theirs) {
            foreach (range(1, 4) as $_) {
                AutomationActionLog::create(['lead_id' => $theirs['won']->id, 'action_type' => 'assign', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()]);
            }
            FollowUp::create(['lead_id' => $theirs['won']->id, 'assigned_to' => $this->b['admin']->id, 'due_at' => now()->subHour(), 'status' => FollowUp::PENDING]);
        });

        $after = $this->asTenant($this->a['tenant'], fn () => [
            SalesIntelligence::figures($this->filters($this->a)->cohort(), null, true, true),
            SalesIntelligence::lossReasons($this->filters($this->a)->cohort()),
            SalesIntelligence::automationShare($this->filters($this->a)),
        ]);

        $this->assertSame($before, $after);

        // And over HTTP: another workspace's project and person are not found.
        $project = $this->asTenant($this->b['tenant'], fn () => Project::create(['name' => 'مشروع الآخرين']));
        $this->actingAs($this->a['admin'])->getJson('/api/v1/reports/sales-intelligence?project_id='.$project->uuid)->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/reports/sales-intelligence?owner_id='.$this->b['admin']->uuid)->assertNotFound();
    }

    // ------------------------------------------------------------------ the endpoint and the reports

    public function test_the_analytics_endpoint_returns_the_same_figures_and_withholds_what_a_person_may_not_see(): void
    {
        $this->seedLeads($this->a);
        $this->actingAs($this->a['admin']);

        $data = $this->getJson('/api/v1/reports/sales-intelligence?days=30')->assertOk()->json('data');
        $this->assertSame(5, $data['sales_intel']['figures']['leads']);
        $this->assertSame(30, $data['sales_intel']['figures']['response_minutes']);
        $this->assertSame(['platform', 'campaign', 'rep'], array_keys($data['sales_breakdown']));
        $this->assertSame('price', $data['loss_reasons']['rows'][0]['key']);
        $this->assertTrue($data['automation_share']['estimate']);
        // No spend was recorded: the cost is a dash, not zero.
        $this->assertNull($data['sales_intel']['figures']['cpl']);

        // Choosing a person turns cost off for the whole answer: ad spend does not belong to a person.
        $owned = $this->getJson('/api/v1/reports/sales-intelligence?owner_id='.$this->a['admin']->uuid)->assertOk()->json('data');
        $this->assertFalse($owned['report']['costs']);
        $this->assertArrayNotHasKey('cpl', $owned['sales_intel']['figures']);

        // A rep who sees only their own leads sees figures over only those, and no money.
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->lead($this->a, ['assigned_to' => $rep->id]);
        $res = $this->actingAs($rep)->getJson('/api/v1/reports/sales-intelligence');
        if ($res->status() === 200) {
            $this->assertSame(1, $res->json('data.sales_intel.figures.leads'));
            $this->assertArrayNotHasKey('revenue', $res->json('data.sales_intel.figures'));
        } else {
            $res->assertForbidden();
        }
    }

    private function spendOnTheLeads(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            $campaign = Campaign::create(['platform' => 'meta', 'name' => 'حملة الذكاء', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $campaign->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 50_000, 'currency' => 'SAR']);
            DB::table('leads')->update(['campaign_ref_id' => $campaign->id]);
        });
    }

    private function share(array $data = []): array
    {
        return $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', $data + ['name' => 'ذكاء', 'template' => 'client'])->assertCreated()->json('data.share');
    }

    public function test_a_live_report_carries_the_sections_and_the_server_withholds_money(): void
    {
        $this->seedLeads($this->a);
        $this->spendOnTheLeads();
        $sections = ['sales_intel' => true, 'sales_breakdown' => true, 'loss_reasons' => true, 'automation_share' => true];

        $plain = $this->share(['sections' => $sections]);
        $data = $this->getJson('/api/v1/shared/reports/'.basename($plain['url']))->assertOk()->json('data');

        $this->assertSame(['sales_intel', 'sales_breakdown', 'loss_reasons', 'automation_share'], array_values(array_intersect($data['sections'], array_keys($sections))));
        $this->assertSame(5, $data['sales_intel']['figures']['leads']);
        $this->assertSame(30, $data['sales_intel']['figures']['response_minutes']);
        $json = json_encode($data);
        foreach (['"cpl"', '"cost_per_opportunity"', '"revenue"', '"avg_deal"', '"spend"'] as $money) {
            $this->assertStringNotContainsString($money, $json, "{$money} must not be in a report that has no cost or revenue section");
        }

        // With the cost section on, the cost is there and it is the same number analytics gives.
        $costed = $this->share(['sections' => $sections + ['kpi_cost' => true]]);
        $with = $this->getJson('/api/v1/shared/reports/'.basename($costed['url']))->assertOk()->json('data');
        $this->assertNotNull($with['sales_intel']['figures']['cpl']);
        $this->assertSame($with['kpis']['cpl'], $with['sales_intel']['figures']['cpl'], 'the cost card and the sales-intelligence card read one spend');
        $this->assertArrayNotHasKey('revenue', $with['sales_intel']['figures']);
        $this->assertNull($with['sales_breakdown']['rep'][0]['cpl'], 'a person has no cost of their own: a dash, not a share of the spend');
    }

    public function test_a_component_can_be_narrowed_and_a_saved_report_keeps_its_own_copy(): void
    {
        $this->seedLeads($this->a);
        $layout = collect(ReportTemplates::layoutFor('client'))->map(fn ($row) => in_array($row['key'], ['sales_intel', 'automation_share'], true) ? ['on' => true] + $row : $row)
            ->map(fn ($row) => $row['key'] === 'sales_intel' ? $row + ['options' => ['metrics' => ['conversion_rate', 'response_minutes']]] : $row)
            ->map(fn ($row) => $row['key'] === 'automation_share' ? $row + ['options' => ['metrics' => ['share', 'estimated_minutes']]] : $row)->all();
        $live = $this->share(['layout' => $layout, 'compare' => true]);

        $data = $this->getJson('/api/v1/shared/reports/'.basename($live['url']))->assertOk()->json('data');
        $this->assertSame(['conversion_rate', 'response_minutes'], array_keys($data['sales_intel']['figures']));
        $this->assertSame(['conversion_rate', 'response_minutes'], array_keys($data['sales_intel']['previous']));
        $this->assertEqualsCanonicalizing(['share', 'estimated_minutes', 'estimated_actions', 'estimate', 'assumption'], array_keys($data['automation_share']));

        // The saved report is the live one frozen: a lead that arrives afterwards is not in it.
        $snapshot = $this->actingAs($this->a['admin'])->postJson("/api/v1/report-shares/{$live['id']}/snapshot")->assertCreated()->json('data.share');
        $this->lead($this->a, [], 1);
        $frozen = $this->getJson('/api/v1/shared/reports/'.basename($snapshot['url']))->assertOk()->json('data');
        $this->assertSame($data['sales_intel']['figures'], $frozen['sales_intel']['figures']);
    }

    public function test_the_executive_summaries_carry_the_same_figures(): void
    {
        $this->seedLeads($this->a);
        $this->asTenant($this->a['tenant'], fn () => AutomationActionLog::create(['action_type' => 'assign', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()]));

        $digest = $this->asTenant($this->a['tenant'], fn () => app(DigestComposer::class)->compose('weekly_executive', $this->a['admin']));
        $labels = array_column($digest['stats'], 'value', 'label');

        $this->assertArrayHasKey('نسبة التحويل', $labels);
        $this->assertSame('30 د', $labels['سرعة أول تواصل'], 'the same median analytics shows');
        $this->assertArrayHasKey('نصيب الأتمتة من العمل', $labels);
        $this->assertStringContainsString('تقدير', implode(' ', array_keys($labels)), 'time saved is labelled an estimate');
    }
}
