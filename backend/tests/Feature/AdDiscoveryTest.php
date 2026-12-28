<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Unqualified sources judged against the workspace's own rate, direct kept apart from unknown, each number equal to its list, and no leak between workspaces. */
class AdDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function leads(array $t, int $n, array $attrs): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $n, $attrs) {
            for ($i = 0; $i < $n; $i++) {
                Lead::create($attrs + ['full_name' => 'ع', 'phone_normalized' => '+9665064'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $t['admin']->id]);
            }
        });
    }

    public function test_flags_the_noisy_source_only_against_the_workspace_rate_and_splits_direct_from_unknown(): void
    {
        $a = $this->provisionTenant('Disc A');
        $b = $this->provisionTenant('Disc B');
        $this->leads($a, 12, ['platform' => 'snapchat', 'campaign_id' => 'S1']);                        // none qualified
        $this->leads($a, 12, ['platform' => 'meta', 'campaign_id' => 'M1', 'status' => 'qualified']);   // all qualified
        $this->leads($a, 3, ['platform' => 'tiktok']);                                                  // too few to judge, and paid with nothing: unknown
        $this->leads($a, 2, ['platform' => 'website']);                                                 // direct
        // Workspace B is all noise: it must change nothing for A.
        $this->leads($b, 50, ['platform' => 'meta', 'campaign_id' => 'M1']);

        $d = $this->actingAs($a['admin'])->getJson('/api/v1/ad-discovery?days=30')->assertOk()->json('data');

        $this->assertSame(['snapchat'], array_column($d['unqualified_sources'], 'source'));
        $this->assertEquals(0, $d['unqualified_sources'][0]['qualified_share']);

        $split = $d['origin_split'];
        $this->assertSame(29, $split['total']);
        $this->assertSame(24, $split['attributed']['count']);
        $this->assertSame(2, $split['direct']['count']);
        $this->assertSame(3, $split['unknown']['count']);

        foreach (['attributed', 'direct', 'unknown'] as $k) {
            $q = parse_url($split[$k]['href'], PHP_URL_QUERY);
            $this->assertSame($split[$k]['count'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), "$k is not its list");
        }

        $s = $d['unqualified_sources'][0];
        $this->assertSame($s['leads'], (int) $this->getJson('/api/v1'.$s['href'].'&per_page=100')->json('meta.total'));
    }

    public function test_content_shared_by_two_ads_is_read_together_by_its_platform_id_and_not_across_workspaces(): void
    {
        $a = $this->provisionTenant('Disc C');
        $b = $this->provisionTenant('Disc D');
        $make = function (array $t, string $creativeExt) {
            return $this->asTenant($t['tenant'], function () use ($creativeExt) {
                $c = Campaign::create(['platform' => 'meta', 'external_id' => 'k', 'name' => 'ك', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
                $cr = Creative::create(['platform' => 'meta', 'external_id' => $creativeExt, 'name' => 'محتوى', 'format' => 'video']);
                foreach (['x1', 'x2'] as $e) {
                    $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => $e, 'name' => $e, 'status' => 'active']);
                    // A click-through that fell: 7 earlier days at 5%, the last 3 at 1%.
                    foreach (range(0, 9) as $d) {
                        MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $c->id, 'ad_id' => $ad->id, 'date' => now()->subDays($d)->toDateString(), 'impressions' => 1000, 'clicks' => $d < 3 ? 10 : 50, 'currency' => 'SAR']);
                    }
                }
            });
        };
        $make($a, 'CR1');
        $make($b, 'CR1');

        $rows = $this->actingAs($a['admin'])->getJson('/api/v1/ad-discovery')->assertOk()->json('data.content');
        $this->assertCount(1, $rows);
        $this->assertSame('CR1', $rows[0]['creative_id']);
        $this->assertSame(2, $rows[0]['ads']);
        $this->assertGreaterThan(50, $rows[0]['fatigue']);
    }

    public function test_content_splits_attribution_and_keeps_each_platforms_claim_apart_from_what_we_received(): void
    {
        $a = $this->provisionTenant('Disc E');
        $b = $this->provisionTenant('Disc F');
        $make = function (array $t, string $status) {
            $this->asTenant($t['tenant'], function () use ($t, $status) {
                $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CRX', 'name' => 'محتوى', 'format' => 'video']);
                foreach (['meta' => 'm1', 'tiktok' => 't1'] as $platform => $ext) {
                    $c = Campaign::create(['platform' => $platform, 'external_id' => 'c'.$ext, 'name' => 'ك', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
                    $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => $ext, 'name' => $ext, 'status' => 'active']);
                    if ($platform === 'meta') {
                        MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $c->id, 'ad_id' => $ad->id, 'date' => $this->workspaceDate(), 'impressions' => 100, 'clicks' => 5, 'leads' => 7, 'currency' => 'SAR']);
                    }
                    foreach ([$status, null] as $st) {
                        $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665065'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform, 'campaign_id' => 'c'.$ext, 'ad_id' => $ext, 'campaign_ref_id' => $c->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
                        $st && LeadAttribution::create(['lead_id' => $lead->id, 'status' => $st, 'window_days' => 30, 'is_current' => true, 'computed_at' => now()]);
                    }
                }
            });
        };
        $make($a, 'inferred');
        $make($b, 'verified'); // another workspace, the same content id

        $row = $this->actingAs($a['admin'])->getJson('/api/v1/ad-discovery')->assertOk()->json('data.content.0');
        $this->assertSame(4, $row['leads']);
        $this->assertSame(2, $row['attribution']['inferred']['count']);
        $this->assertSame(0, $row['attribution']['verified']['count']);
        $this->assertSame(2, $row['attribution']['none']['count']);
        $this->assertSame($row['leads'], collect($row['attribution'])->sum('count'));
        foreach ($row['attribution'] as $part) {
            $q = parse_url($part['href'], PHP_URL_QUERY);
            $this->assertSame($part['count'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'));
        }

        $by = collect($row['by_platform'])->keyBy('platform');
        $this->assertSame(7, $by['meta']['claimed']);
        $this->assertSame(2, $by['meta']['received']);
        $this->assertNull($by['tiktok']['claimed']); // it sent nothing: a dash, not zero
        $this->assertSame(2, $by['tiktok']['received']);
        $this->assertNull($row['asset_claims']['value']);
        $this->assertSame('not_stored_per_asset', $row['asset_claims']['reason']);
    }

    public function test_the_previous_window_exists_only_when_asked_is_null_when_empty_and_ignores_another_workspace(): void
    {
        $a = $this->provisionTenant('Prev A');
        $b = $this->provisionTenant('Prev B');
        $this->leads($a, 3, ['platform' => 'meta', 'campaign_id' => 'M1']);
        $this->leads($a, 2, ['platform' => 'website']);
        $this->leads($b, 9, ['platform' => 'meta', 'campaign_id' => 'M1']);
        // Move A's two website leads and B's nine into the window before this one (30 days back from the start of this one).
        $this->asTenant($a['tenant'], fn () => Lead::query()->where('platform', 'website')->update(['created_at' => now()->subDays(40)]));
        $this->asTenant($b['tenant'], fn () => Lead::query()->update(['created_at' => now()->subDays(40)]));

        $plain = $this->actingAs($a['admin'])->getJson('/api/v1/ad-discovery?days=30')->assertOk()->json('data');
        $this->assertArrayNotHasKey('previous', $plain); // comparison off: no key at all

        $cmp = $this->getJson('/api/v1/ad-discovery?days=30&compare=1')->assertOk()->json('data');
        $this->assertSame(3, $cmp['origin_split']['attributed']['count']);
        $this->assertSame(['attributed' => 0, 'direct' => 2, 'unknown' => 0, 'total' => 2], $cmp['previous']['origin_split']);

        // A workspace with nothing before has null, not zeros; B's nine never reach A.
        $c = $this->provisionTenant('Prev C');
        $this->assertNull($this->actingAs($c['admin'])->getJson('/api/v1/ad-discovery?days=30&compare=1')->json('data.previous.origin_split'));
    }
}
