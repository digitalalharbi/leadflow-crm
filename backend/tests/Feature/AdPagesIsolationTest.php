<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The creatives list and every read behind the single-ad page answer from the person's own workspace only:
 * the same platform ad id in two workspaces is two ads, and a workspace without it sees nothing and gets 404.
 */
class AdPagesIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function plant(array $t, string $name): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $name) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'حملة '.$name, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CR', 'name' => 'محتوى '.$name, 'format' => 'image']);
            $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => 'AD-SHARED', 'name' => 'إعلان '.$name, 'status' => 'active']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $c->id, 'ad_id' => $ad->id, 'date' => now()->toDateString(), 'spend_minor' => 10000, 'impressions' => 100, 'clicks' => 4, 'currency' => 'SAR']);
            Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665077'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'C1', 'ad_id' => 'AD-SHARED', 'campaign_ref_id' => $c->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
        });
    }

    public function test_creatives_and_the_ad_page_reads_never_show_another_workspaces_ad(): void
    {
        $a = $this->provisionTenant('Pages A');
        $b = $this->provisionTenant('Pages B');
        $c = $this->provisionTenant('Pages C'); // owns no ad at all
        $this->plant($a, 'أ');
        $this->plant($b, 'ب');
        $day = '&from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString();

        // /creatives: each workspace lists exactly its own ad; the empty one lists none.
        $rows = $this->actingAs($a['admin'])->getJson('/api/v1/creatives')->assertOk()->json('data.creatives');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('أ', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('ب', json_encode($rows, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->actingAs($c['admin'])->getJson('/api/v1/creatives')->assertOk()->json('data.creatives'));

        // The ad page's figures, chain and detail: the same platform id answers each workspace's own, and a third gets nothing.
        $kpi = fn (array $t) => collect($this->actingAs($t['admin'])->getJson('/api/v1/ad-kpis?level=ad'.$day)->assertOk()->json('data.rows'));
        $this->assertSame('إعلان أ', $kpi($a)->firstWhere('external_id', 'AD-SHARED')['name']);
        $this->assertSame('إعلان ب', $kpi($b)->firstWhere('external_id', 'AD-SHARED')['name']);
        $this->assertCount(0, $kpi($c));

        $chain = fn (array $t) => $this->actingAs($t['admin'])->getJson('/api/v1/ad-hierarchy?level=campaign&hier[source]=meta&hier[ad]=AD-SHARED'.$day)->assertOk()->json('data.rows');
        $this->assertCount(1, $chain($a));
        $this->assertSame(1, $chain($a)[0]['leads']);
        $this->assertSame(0, collect($chain($c))->sum('leads'));

        $this->actingAs($a['admin'])->getJson('/api/v1/ad-detail?source=meta&ad=AD-SHARED')->assertOk();
        $this->actingAs($c['admin'])->getJson('/api/v1/ad-detail?source=meta&ad=AD-SHARED')->assertNotFound();
    }
}
