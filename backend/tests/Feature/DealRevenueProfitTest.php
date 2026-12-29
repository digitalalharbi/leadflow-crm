<?php

namespace Tests\Feature;

use App\Domain\Access\Permissions;
use App\Domain\Campaigns\CampaignMetrics;
use App\Enums\Role;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revenue and profit of an ad and a campaign come from the deal values people recorded on won leads.
 * Absent is a dash (null), never a zero; the figure equals the sum of the list it opens; another workspace is never in it.
 *
 * Tenant isolation: `test_another_workspaces_won_deal_is_in_neither_the_ad_nor_the_campaign_revenue` — a won lead of
 * workspace B that points at workspace A's ad id (by a forged reference) adds nothing to A, and A's rows never list B's ads.
 */
class DealRevenueProfitTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Deals A');
        $this->b = $this->provisionTenant('Deals B');
    }

    /** @return array{campaign:Campaign, ad:Ad} */
    private function ad(array $t, string $name, ?int $spendMinor): array
    {
        return $this->asTenant($t['tenant'], function () use ($name, $spendMinor) {
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => 'c-'.$name, 'name' => 'حملة '.$name, 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);
            $ad = Ad::create(['campaign_id' => $campaign->id, 'external_id' => 'a-'.$name, 'name' => $name, 'status' => 'active']);

            if ($spendMinor !== null) {
                MetricSnapshot::create(['campaign_id' => $campaign->id, 'ad_id' => $ad->id, 'platform' => 'meta', 'level' => 'ad', 'date' => $this->workspaceDate(), 'spend_minor' => $spendMinor, 'currency' => 'SAR']);
                MetricSnapshot::create(['campaign_id' => $campaign->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => $this->workspaceDate(), 'spend_minor' => $spendMinor, 'currency' => 'SAR']);
            }

            return ['campaign' => $campaign, 'ad' => $ad];
        });
    }

    private function lead(array $t, array $x, string $status, ?int $dealMinor): void
    {
        $this->asTenant($t['tenant'], function () use ($x, $status, $dealMinor) {
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665077'.str_pad((string) (++$this->seq), 5, '0', STR_PAD_LEFT), 'status' => $status]);
            DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $x['ad']->id, 'campaign_ref_id' => $x['campaign']->id, 'deal_value_minor' => $dealMinor]);
        });
    }

    private function row(array $t, Ad $ad): array
    {
        $rows = $this->actingAs($t['admin'])->getJson('/api/v1/creatives?days=30')->assertOk()->json('data.creatives');

        return collect($rows)->firstWhere('id', $ad->uuid) ?? [];
    }

    public function test_revenue_and_profit_come_from_recorded_deal_values_and_spend(): void
    {
        $x = $this->ad($this->a, 'one', 30000);
        $this->lead($this->a, $x, 'won', 5000000);
        $this->lead($this->a, $x, 'won', 1000000);
        $this->lead($this->a, $x, 'new', null);

        $row = $this->row($this->a, $x['ad']);

        $this->assertEquals(60000.0, $row['revenue']);
        $this->assertEquals(59700.0, $row['profit']);
        $this->assertEquals(200.0, $row['roas']);
        $this->assertSame(0, $row['won_unpriced']);
    }

    public function test_won_leads_without_a_recorded_value_make_revenue_and_profit_absent_not_zero(): void
    {
        $x = $this->ad($this->a, 'unpriced', 30000);
        $this->lead($this->a, $x, 'won', null);

        $row = $this->row($this->a, $x['ad']);

        $this->assertNull($row['revenue']);
        $this->assertNull($row['profit']);
        $this->assertNull($row['roas']);
        $this->assertSame(1, $row['won_unpriced']);
    }

    public function test_leads_without_a_win_is_a_measured_zero_and_profit_is_the_spend_lost(): void
    {
        $x = $this->ad($this->a, 'nowin', 30000);
        $this->lead($this->a, $x, 'new', null);

        $row = $this->row($this->a, $x['ad']);

        $this->assertSame(0.0, (float) $row['revenue']);
        $this->assertNotNull($row['revenue']);
        $this->assertEquals(-300.0, $row['profit']);
    }

    public function test_an_ad_with_no_leads_and_no_spend_has_nothing_to_measure(): void
    {
        $x = $this->ad($this->a, 'empty', null);

        $row = $this->row($this->a, $x['ad']);

        $this->assertNull($row['revenue']);
        $this->assertNull($row['profit']);
    }

    public function test_profit_is_absent_without_synced_spend_while_revenue_stays(): void
    {
        $x = $this->ad($this->a, 'nospend', null);
        $this->lead($this->a, $x, 'won', 250000);

        $row = $this->row($this->a, $x['ad']);

        $this->assertEquals(2500.0, $row['revenue']);
        $this->assertNull($row['profit']);
        $this->assertNull($row['roas']);
    }

    public function test_the_number_equals_the_sum_of_the_list_it_opens(): void
    {
        $x = $this->ad($this->a, 'list', 10000);
        $this->lead($this->a, $x, 'won', 123400);
        $this->lead($this->a, $x, 'won', 876600);
        $this->lead($this->a, $x, 'lost', 5555500);
        $other = $this->ad($this->a, 'other', 10000);
        $this->lead($this->a, $other, 'won', 7777700);

        $row = $this->row($this->a, $x['ad']);
        $list = $this->actingAs($this->a['admin'])
            ->getJson('/api/v1/leads?'.http_build_query(['ad_ref' => [$x['ad']->uuid], 'status' => ['won'], 'date_from' => $this->workspaceDate(29), 'date_to' => $this->workspaceDate(), 'totals' => 'deal_value']))
            ->assertOk()->json();

        $this->assertSame(2, $list['meta']['total']);
        $this->assertEqualsWithDelta($row['revenue'], $list['meta']['deal_value_total'], 0.001);
        $this->assertSame(0, $list['meta']['deal_value_unpriced']);
        $this->assertEquals(10000.0, $row['revenue']);
    }

    public function test_the_campaign_row_and_total_carry_the_same_rule(): void
    {
        $x = $this->ad($this->a, 'camp', 20000);
        $this->lead($this->a, $x, 'won', 400000);
        $unpriced = $this->ad($this->a, 'campu', 10000);
        $this->lead($this->a, $unpriced, 'won', null);
        $idle = $this->ad($this->a, 'campidle', null);

        [$rows, $totals] = $this->asTenant($this->a['tenant'], function () {
            $m = new CampaignMetrics(null, CarbonImmutable::instance(WorkspaceDay::daysAgo(10)), CarbonImmutable::instance(WorkspaceDay::end()));
            $rows = collect($m->rows());

            return [$rows->keyBy('name'), $m->totals($rows->all())];
        });

        $this->assertEquals(4000.0, $rows['حملة camp']['revenue']);
        $this->assertEqualsWithDelta($rows['حملة camp']['revenue'] - $rows['حملة camp']['spend'], $rows['حملة camp']['profit'], 0.001);
        $this->assertNull($rows['حملة campu']['revenue']);
        $this->assertNull($rows['حملة campu']['profit']);
        $this->assertSame(1, $rows['حملة campu']['won_unpriced']);
        $this->assertNull($rows['حملة campidle']['revenue']);
        $this->assertEquals(4000.0, $totals['revenue']);
        $this->assertEqualsWithDelta($rows['حملة camp']['profit'], $totals['profit'], 0.001);
        $this->assertSame(1, $totals['won_unpriced']);
    }

    public function test_another_workspaces_won_deal_is_in_neither_the_ad_nor_the_campaign_revenue(): void
    {
        $x = $this->ad($this->a, 'iso', 10000);
        $this->lead($this->a, $x, 'won', 100000);
        $mine = $this->ad($this->b, 'bmine', 10000);
        $this->lead($this->b, $mine, 'won', 9900000);
        // A won lead of workspace B that carries workspace A's ad and campaign ids.
        $this->lead($this->b, $x, 'won', 8800000);

        $row = $this->row($this->a, $x['ad']);

        $this->assertEquals(1000.0, $row['revenue']);
        $this->assertSame([], $this->row($this->a, $mine['ad']), 'workspace A never lists workspace B ads');
        $campaigns = $this->asTenant($this->a['tenant'], fn () => collect((new CampaignMetrics(null, CarbonImmutable::instance(WorkspaceDay::daysAgo(10)), CarbonImmutable::instance(WorkspaceDay::end())))->rows())->keyBy('name'));
        $this->assertEquals(1000.0, $campaigns['حملة iso']['revenue']);
        $this->assertCount(1, $campaigns);
    }

    public function test_a_person_without_the_revenue_permission_never_receives_the_money_of_a_list(): void
    {
        $x = $this->ad($this->a, 'hide', 10000);
        $this->lead($this->a, $x, 'won', 100000);
        $rep = $this->makeUser($this->a['tenant'], Role::ClientViewer);
        $this->assertFalse(Permissions::has($rep, 'revenue.view'), 'the fixture role must lack the permission');

        $meta = $this->actingAs($rep)->getJson('/api/v1/leads?totals=deal_value')->assertOk()->json('meta');

        $this->assertArrayNotHasKey('deal_value_total', $meta);
        $this->assertArrayNotHasKey('deal_value_unpriced', $meta);
    }
}
