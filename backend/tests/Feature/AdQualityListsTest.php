<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The quality steps of every ad level (campaign, ad set, ad) equal the list their link opens, and the same ids in another workspace change nothing. */
class AdQualityListsTest extends TestCase
{
    use RefreshDatabase;

    private const LINKS = ['contacted' => 'funnel=contacted', 'qualified' => 'funnel=qualified', 'opportunities' => 'funnel=opportunity', 'visits' => 'funnel=visit', 'reservations' => 'funnel=reservation', 'won' => 'funnel=won', 'lost' => 'status[]=lost'];

    private function plant(array $t, array $statuses): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $statuses) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            $s = AdSet::create(['campaign_id' => $c->id, 'external_id' => 'S1', 'name' => 'م', 'status' => 'active']);
            $ad = Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'external_id' => 'A1', 'name' => 'ع', 'status' => 'active']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $c->id, 'ad_id' => $ad->id, 'date' => now()->toDateString(), 'spend_minor' => 1000, 'currency' => 'SAR']);
            foreach ($statuses as $st) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665066'.self::uniqueDigits(5), 'status' => $st, 'platform' => 'meta', 'campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1', 'campaign_ref_id' => $c->id, 'ad_set_ref_id' => $s->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
            }
        });
    }

    public function test_each_level_figure_equals_its_list_and_another_workspace_does_not_leak(): void
    {
        $a = $this->provisionTenant('Qual A');
        $b = $this->provisionTenant('Qual B');
        $this->plant($a, ['new', 'contacted', 'qualified', 'won', 'lost', 'lost']);
        $this->plant($b, ['won', 'won', 'won', 'lost', 'qualified']); // same ids, other numbers

        $day = 'date_from='.now()->subDay()->toDateString().'&date_to='.now()->addDay()->toDateString();
        $hier = ['campaign' => 'hier[source]=meta&hier[campaign]=C1', 'ad_set' => 'hier[source]=meta&hier[ad_set]=S1', 'ad' => 'hier[source]=meta&hier[ad]=A1'];
        $this->actingAs($a['admin']);

        foreach ($hier as $level => $scope) {
            $rows = $this->getJson("/api/v1/ad-kpis?level={$level}&from=".now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString())->assertOk()->json('data.rows');
            $kpis = $rows[0]['kpis'];
            $this->assertSame(6, $kpis['leads']['value'], $level);
            foreach (self::LINKS as $key => $filter) {
                $list = (int) $this->getJson('/api/v1/leads?'.$scope.'&'.$filter.'&'.$day.'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($kpis[$key]['value'], $list, "{$level}.{$key} is not its list");
            }
        }

        $this->assertSame(2, $this->getJson('/api/v1/leads?'.$hier['ad'].'&status[]=lost&'.$day)->json('meta.total'));
        $this->assertSame(1, $this->actingAs($b['admin'])->getJson('/api/v1/leads?'.$hier['ad'].'&status[]=lost&'.$day)->json('meta.total'));
    }

    public function test_content_level_steps_equal_their_lists_and_ignore_another_workspace(): void
    {
        $a = $this->provisionTenant('Qual C');
        $b = $this->provisionTenant('Qual D');
        foreach ([[$a, ['new', 'qualified', 'won', 'lost']], [$b, ['won', 'won', 'lost']]] as [$t, $statuses]) {
            $this->asTenant($t['tenant'], function () use ($t, $statuses) {
                $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
                $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CR1', 'name' => 'م', 'format' => 'image']);
                $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => 'A1', 'name' => 'ع', 'status' => 'active']);
                foreach ($statuses as $st) {
                    Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665067'.self::uniqueDigits(5), 'status' => $st, 'platform' => 'meta', 'campaign_id' => 'C1', 'ad_id' => 'A1', 'campaign_ref_id' => $c->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
                }
            });
        }
        $day = 'date_from='.now()->subDay()->toDateString().'&date_to='.now()->addDay()->toDateString();
        $this->actingAs($a['admin']);
        $row = collect($this->getJson('/api/v1/ad-hierarchy?level=content&hier[source]=meta&hier[ad]=A1&quality=1&'.$day)->assertOk()->json('data.rows'))->firstWhere('id', 'CR1');
        $this->assertSame(4, $row['leads']);
        foreach (self::LINKS as $key => $filter) {
            $list = (int) $this->getJson('/api/v1/leads?hier[source]=meta&hier[content]=CR1&'.$filter.'&'.$day.'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($row['quality'][$key], $list, "content.{$key} is not its list");
        }
        $this->assertSame(1, $row['quality']['won']);
        // Without the flag there is no quality key; a row with no leads at the step is not invented.
        $this->assertArrayNotHasKey('quality', $this->getJson('/api/v1/ad-hierarchy?level=content&hier[source]=meta&hier[ad]=A1&'.$day)->json('data.rows.0'));
    }
}
