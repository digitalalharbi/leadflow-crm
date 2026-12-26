<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Support\Facades\DB;

/**
 * The content (ads) and site sections carry the earlier period from real-shaped ads, snapshots, links and clicks, with the
 * numbers worked out by hand, and another workspace's identical data is in none of it.
 */
class SharedAdsSitePreviousTest extends AdSectionsFixture
{
    private function leadsOn(array $t, $ad, int $count, int $daysAgo, int $won, ?int $linkId = null): void
    {
        $this->asTenant($t['tenant'], function () use ($ad, $count, $daysAgo, $won, $linkId) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665530'.self::uniqueDigits(5), 'status' => $i <= $won ? 'won' : 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $ad->id, 'first_touch_link_id' => $linkId, 'created_at' => now()->subDays($daysAgo)]);
            }
        });
    }

    private function snapshot(array $t, array $work, int $minor, int $daysAgo): void
    {
        $this->asTenant($t['tenant'], fn () => MetricSnapshot::create(['project_id' => $work['p1']->id, 'platform' => 'meta', 'level' => 'ad', 'campaign_id' => $work['ad1']->campaign_id, 'ad_set_id' => $work['ad1']->ad_set_id, 'ad_id' => $work['ad1']->id, 'date' => now()->subDays($daysAgo)->toDateString(), 'spend_minor' => $minor, 'currency' => 'SAR']));
    }

    private function click(array $t, TrackingLink $link, int $daysAgo, string $visitor): void
    {
        $this->asTenant($t['tenant'], fn () => TrackingEvent::create(['tracking_link_id' => $link->id, 'visitor_id' => $visitor, 'event_type' => 'click', 'occurred_at' => now()->subDays($daysAgo), 'dedupe_key' => "{$visitor}-{$daysAgo}-".uniqid()]));
    }

    public function test_content_carries_hand_counted_earlier_figures_and_nothing_from_another_workspace(): void
    {
        $a = $this->provisionTenant('Ads Prev A');
        $b = $this->provisionTenant('Ads Prev B');
        $wa = $this->seedAdWork($a, 'a');
        $wb = $this->seedAdWork($b, 'b');
        // Fixture rows sit on day 1 (5 + 7 leads, spend 1234.00 each ad): this period. Earlier period (days 8 to 14): 4 leads on ad 1, 1 won, spend 50.00.
        $this->leadsOn($a, $wa['ad1'], 4, 10, 1);
        $this->snapshot($a, $wa, 5_000, 10);
        $this->leadsOn($b, $wb['ad1'], 9, 10, 9);
        $this->snapshot($b, $wb, 900_000, 10);

        $report = $this->linkFor($a, ['content', 'kpi_cost'], ['compare' => true, 'days' => 7])['payload'];
        $row = collect($report['content'])->firstWhere('name', 'إعلان واحد a');

        $this->assertSame(5, $row['leads']);
        $this->assertEquals(['leads' => 4, 'qualified' => 1, 'won' => 1, 'spend' => 50.0, 'cpql' => 50.0], array_intersect_key($row['previous'], array_flip(['leads', 'qualified', 'won', 'spend', 'cpql'])), "another workspace's 9 leads and 9000.00 are not added");
    }

    public function test_content_hides_the_earlier_money_when_the_cost_section_is_off_and_holds_no_previous_when_comparison_is_off(): void
    {
        $a = $this->provisionTenant('Ads Prev C');
        $wa = $this->seedAdWork($a, 'c');
        $this->leadsOn($a, $wa['ad1'], 4, 10, 1);
        $this->snapshot($a, $wa, 5_000, 10);

        $noMoney = collect($this->linkFor($a, ['content'], ['compare' => true, 'days' => 7])['payload']['content'])->firstWhere('name', 'إعلان واحد c');
        $this->assertArrayNotHasKey('spend', $noMoney['previous']);
        $this->assertArrayNotHasKey('cpql', $noMoney['previous']);

        $off = collect($this->linkFor($a, ['content', 'kpi_cost'], ['compare' => false, 'days' => 7])['payload']['content'])->firstWhere('name', 'إعلان واحد c');
        $this->assertArrayNotHasKey('previous', $off);
    }

    public function test_site_carries_hand_counted_earlier_clicks_and_leads_for_this_workspace_only(): void
    {
        $a = $this->provisionTenant('Site Prev A');
        $b = $this->provisionTenant('Site Prev B');
        $wa = $this->seedAdWork($a, 's');
        $wb = $this->seedAdWork($b, 't');
        $la = $this->asTenant($a['tenant'], fn () => TrackingLink::create(['token' => 'siteprva', 'name' => 'رابط أ', 'channel' => 'meta']));
        $lb = $this->asTenant($b['tenant'], fn () => TrackingLink::create(['token' => 'siteprvb', 'name' => 'رابط أ', 'channel' => 'meta']));
        // This period: 3 clicks by 2 visitors, 2 leads. Earlier period: 2 clicks by 2 visitors, 1 lead.
        foreach ([['v1', 1], ['v1', 2], ['v2', 1]] as [$v, $d]) {
            $this->click($a, $la, $d, $v);
        }
        foreach ([['v3', 10], ['v4', 11]] as [$v, $d]) {
            $this->click($a, $la, $d, $v);
        }
        $this->leadsOn($a, $wa['ad1'], 2, 1, 0, $la->id);
        $this->leadsOn($a, $wa['ad1'], 1, 10, 0, $la->id);
        foreach (range(1, 5) as $i) {
            $this->click($b, $lb, 10, "b{$i}");
        }

        $row = collect($this->linkFor($a, ['site'], ['compare' => true, 'days' => 7])['payload']['site'])->firstWhere('name', 'رابط أ');

        $this->assertSame(['clicks' => 3, 'visitors' => 2, 'leads' => 2], array_intersect_key($row, array_flip(['clicks', 'visitors', 'leads'])));
        $this->assertEquals(['clicks' => 2, 'visitors' => 2, 'leads' => 1], array_intersect_key($row['previous'], array_flip(['clicks', 'visitors', 'leads'])), "another workspace's 5 clicks are not added");
    }
}
