<?php

namespace Tests\Feature;

use App\Domain\Insights\OperationalSignals;
use App\Models\Campaign;
use App\Models\ClientRule;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Support\WorkspaceDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The four operational signals: each with a reason, evidence, confidence, a sample and a list link; judged per workspace. */
class OperationalSignalsTest extends TestCase
{
    use RefreshDatabase;

    private function leads(array $t, int $n, int $daysAgo, array $attrs = []): void
    {
        $this->asTenant($t['tenant'], function () use ($n, $daysAgo, $attrs) {
            for ($i = 0; $i < $n; $i++) {
                $l = Lead::create($attrs + ['full_name' => "ع {$i}", 'phone_normalized' => '+9665099'.self::uniqueDigits(5), 'status' => 'new']);
                DB::table('leads')->where('id', $l->id)->update(['created_at' => WorkspaceDay::today()->subDays($daysAgo)->setTime(12, 0)]);
            }
        });
    }

    private function detect(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => app(OperationalSignals::class)->detect());
    }

    private function kinds(array $signals): array
    {
        return array_column($signals, 'kind');
    }

    public function test_a_campaign_spending_over_its_daily_budget_is_a_budget_anomaly_by_the_clients_line_and_not_in_another_workspace(): void
    {
        $a = $this->provisionTenant('Sig A');
        $b = $this->provisionTenant('Sig B');
        foreach ([$a, $b] as $t) {
            $this->asTenant($t['tenant'], fn () => ClientRule::create(['max_budget_change_pct' => 20]));
        }
        $this->asTenant($a['tenant'], function () {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'sg1', 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]);
            foreach (range(1, 4) as $d) {
                MetricSnapshot::create(['campaign_id' => $c->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => $this->workspaceDate($d), 'spend_minor' => $d === 1 ? 15000 : 10000, 'impressions' => 1, 'clicks' => 1]);
            }
        });

        $s = collect($this->detect($a))->firstWhere('kind', 'budget_anomaly');
        $this->assertSame('spent_over_daily_budget', $s['reason']);
        $this->assertSame(150.0, (float) $s['evidence']['yesterday_share_of_daily_pct']);
        $this->assertSame(20, $s['evidence']['line_pct']);
        $this->assertSame('low', $s['confidence']);
        $this->assertNotNull($s['link']);
        $this->assertNotContains('budget_anomaly', $this->kinds($this->detect($b)));
    }

    public function test_a_source_that_went_quiet_is_found_and_a_thin_one_is_not(): void
    {
        $a = $this->provisionTenant('Silence A');
        $this->leads($a, 12, 10, ['platform' => 'meta']);       // steady until 10 days ago, nothing since
        $this->leads($a, 3, 10, ['platform' => 'tiktok']);       // too few to have a rhythm

        $signals = $this->detect($a);
        $s = collect($signals)->firstWhere('kind', 'source_silence');
        $this->assertSame('meta', $s['scope']);
        $this->assertSame(10, $s['evidence']['days_quiet']);
        $this->assertSame(12, $s['sample']);
        $this->assertCount(1, array_filter($signals, fn ($x) => $x['kind'] === 'source_silence'));
    }

    public function test_customers_waiting_past_the_target_are_counted_by_the_list_rule(): void
    {
        $a = $this->provisionTenant('Overdue A');
        $b = $this->provisionTenant('Overdue B');
        $this->leads($a, 6, 2);
        $this->leads($b, 1, 2);

        $s = collect($this->detect($a))->firstWhere('kind', 'reply_overdue');
        $this->assertSame(6, $s['evidence']['waiting']);
        $this->assertSame('/leads?view=awaiting_contact', $s['link']);
        $this->assertSame(6, $this->actingAs($a['admin'])->getJson('/api/v1/leads?view=awaiting_contact')->json('meta.total'), 'the number is the list it opens');
        $this->assertNotContains('reply_overdue', $this->kinds($this->detect($b)));
    }

    public function test_one_campaigns_quality_drop_is_judged_against_its_own_history(): void
    {
        $a = $this->provisionTenant('Quality A');
        $camp = $this->asTenant($a['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'q1', 'name' => 'حملة جودة', 'origin' => 'sync', 'status' => 'active']));
        $this->leads($a, 20, 3, ['campaign_ref_id' => $camp->id]);                                  // recent: none qualified
        $this->leads($a, 20, 15, ['campaign_ref_id' => $camp->id, 'status' => 'qualified']);         // earlier: all qualified
        $this->leads($a, 20, 18, ['campaign_ref_id' => $camp->id, 'status' => 'qualified']);

        $s = collect($this->detect($a))->firstWhere('kind', 'quality_drop');
        $this->assertSame('حملة جودة', $s['scope']);
        $this->assertSame(0.0, (float) $s['evidence']['recent_qualified_pct']);
        $this->assertSame(20, $s['sample']);
        $this->assertSame('medium', $s['confidence']);
        $this->assertSame('/leads?campaign_ref='.$camp->uuid, $s['link']);
    }
}
