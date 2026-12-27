<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The registry's ad figures: ratios from their own base, a dash with a reason where there is none (never zero), two currencies
 * never added, reach never invented, and another workspace's spend and leads change nothing.
 */
class AdKpisTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(array $t, string $ext, array $days, array $leads = []): Campaign
    {
        return $this->asTenant($t['tenant'], function () use ($t, $ext, $days, $leads) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => $ext, 'name' => 'حملة '.$ext, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            foreach ($days as $i => [$spend, $impr, $clicks, $cur]) {
                MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDays($i)->toDateString(), 'spend_minor' => $spend, 'impressions' => $impr, 'clicks' => $clicks, 'leads' => 1, 'currency' => $cur]);
            }
            foreach ($leads as $status) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665063'.self::uniqueDigits(5), 'status' => $status, 'platform' => 'meta', 'campaign_id' => $ext, 'campaign_ref_id' => $c->id, 'assigned_to' => $t['admin']->id]);
            }

            return $c;
        });
    }

    private function row(array $rows, string $ext): array
    {
        return collect($rows)->firstWhere('external_id', $ext)['kpis'];
    }

    public function test_figures_follow_the_rules_and_ignore_another_workspace(): void
    {
        $a = $this->provisionTenant('Kpi Ad A');
        $b = $this->provisionTenant('Kpi Ad B');
        $this->campaign($a, 'ok', [[10000, 20000, 400, 'SAR'], [20000, 30000, 200, 'SAR']], ['new', 'new']);
        $this->campaign($a, 'nolead', [[5000, 1000, 10, 'SAR']]);
        $this->campaign($a, 'mixed', [[1000, 100, 1, 'SAR'], [1000, 100, 1, 'USD']], ['new']);
        $this->campaign($b, 'ok', [[999999, 1, 1, 'SAR']], ['new']);

        $res = $this->actingAs($a['admin'])->getJson('/api/v1/ad-kpis?level=campaign&from='.now()->subDays(3)->toDateString().'&to='.now()->toDateString())->assertOk()->json('data.rows');

        $ok = $this->row($res, 'ok');
        $this->assertEquals(300.0, $ok['spend']['value']);
        $this->assertSame(600, $ok['clicks']['value']);
        $this->assertEquals(1.2, $ok['ctr']['value']);
        $this->assertEquals(0.5, $ok['cpc']['value']);
        $this->assertEquals(6.0, $ok['cpm']['value']);
        $this->assertEquals(150.0, $ok['cpl']['value']);
        $this->assertSame(2, $ok['leads']['value']);
        $this->assertSame(2, $ok['platform_leads']['value']);

        // No lead: the cost per lead is a dash, not zero or the whole spend.
        $nolead = $this->row($res, 'nolead');
        $this->assertNull($nolead['cpl']['value']);
        $this->assertSame('zero_denominator', $nolead['cpl']['reason']);
        $this->assertNull($nolead['cost_per_qualified']['value']);

        // Two currencies are never one number.
        $mixed = $this->row($res, 'mixed');
        $this->assertSame('mixed_currency', $mixed['spend']['reason']);
        $this->assertSame('mixed_currency', $mixed['cpl']['reason']);
        $this->assertSame(2, $mixed['clicks']['value']);

        // Reach is never invented.
        $this->assertSame('available_not_stored', $ok['reach']['reason']); // Meta documents it, we do not keep it yet
        $this->assertSame('available_not_stored', $ok['video_views']['reason']);

        $this->assertCount(3, $res, 'workspace B has no row here');
    }

    public function test_the_registry_lists_the_ad_figures_with_unambiguous_keys(): void
    {
        $a = $this->provisionTenant('Kpi Ad C');
        $rows = collect($this->actingAs($a['admin'])->getJson('/api/v1/kpis')->assertOk()->json('data.kpis'));
        $ads = $rows->where('kind', 'ad')->pluck('key');
        $this->assertSame($ads->unique()->count(), $ads->count());
        $this->assertEmpty($ads->intersect($rows->where('kind', '!=', 'ad')->pluck('key'))->all(), 'an ad figure never shares a key with a lead figure');
        $keys = $rows->pluck('key');
        $this->assertTrue($keys->contains('ad_cpl'));
        $this->assertNull($rows->firstWhere('key', 'ad_cpl')['count']);
    }

    public function test_reach_frequency_and_video_are_never_numbers_and_never_added_across_platforms(): void
    {
        $a = $this->provisionTenant('Reach A');
        $this->asTenant($a['tenant'], function () {
            foreach (['meta' => 'm', 'linkedin' => 'l', 'tiktok' => 't'] as $platform => $e) {
                $c = Campaign::create(['platform' => $platform, 'external_id' => 'c'.$e, 'name' => 'ح'.$e, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
                MetricSnapshot::create(['platform' => $platform, 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->toDateString(), 'spend_minor' => 1000, 'impressions' => 100, 'clicks' => 5, 'currency' => 'SAR']);
            }
        });

        $rows = $this->actingAs($a['admin'])->getJson('/api/v1/ad-kpis?level=campaign&from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString())->assertOk()->json('data.rows');
        $this->assertCount(3, $rows);
        foreach ($rows as $r) {
            foreach (['reach', 'frequency', 'video_views', 'video_completion'] as $k) {
                $this->assertNull($r['kpis'][$k]['value'], "{$r['name']} {$k} must be a dash");
                $this->assertContains($r['kpis'][$k]['reason'], ['available_not_stored', 'not_provided'], "{$r['name']} {$k} needs its reason");
            }
        }
    }
}
