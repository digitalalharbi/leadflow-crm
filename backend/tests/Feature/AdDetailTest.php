<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdMetricAvailability;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One ad by its platform id: preview, budget, schedule and the availability matrix; another workspace gets 404 on the very same id. */
class AdDetailTest extends TestCase
{
    use RefreshDatabase;

    private function ad(array $t, string $headline): void
    {
        $this->asTenant($t['tenant'], function () use ($headline) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active', 'daily_budget_minor' => 5000, 'lifetime_budget_minor' => 100000, 'currency' => 'SAR', 'objective' => 'leads']);
            $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CR', 'name' => 'م', 'format' => 'video', 'headline' => $headline, 'call_to_action' => 'SIGN_UP']);
            $ad = Ad::create(['campaign_id' => $c->id, 'creative_id' => $cr->id, 'external_id' => 'SAME-AD', 'name' => 'إعلان', 'status' => 'active']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->toDateString(), 'spend_minor' => 30000, 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $c->id, 'ad_id' => $ad->id, 'date' => now()->toDateString(), 'spend_minor' => 10000, 'impressions' => 500, 'clicks' => 5, 'currency' => 'SAR']);
        });
    }

    public function test_detail_reads_preview_budget_and_availability_and_never_another_workspaces_ad(): void
    {
        $a = $this->provisionTenant('Detail A');
        $b = $this->provisionTenant('Detail B');
        $c = $this->provisionTenant('Detail C'); // no such ad at all
        $this->ad($a, 'عنوان أ');
        $this->ad($b, 'عنوان ب');

        $r = $this->actingAs($a['admin'])->getJson('/api/v1/ad-detail?source=facebook&ad=SAME-AD')->assertOk()->json('data.ad');
        $this->assertSame('عنوان أ', $r['preview']['headline']);
        $this->assertEquals(700, $r['budget']['remaining']);
        $this->assertEquals(50, $r['budget']['daily']);
        $this->assertCount(1, $r['daily']);
        $this->assertSame('stored', $r['availability']['budget']['state']);
        $this->assertSame('available_not_stored', $r['availability']['video_views']['state']);
        $this->assertSame('available_not_stored', $r['availability']['reach']['state']);

        // The same platform id in another workspace answers its own, never mine; a workspace without it gets 404.
        $this->assertSame('عنوان ب', $this->actingAs($b['admin'])->getJson('/api/v1/ad-detail?source=meta&ad=SAME-AD')->json('data.ad.preview.headline'));
        $this->actingAs($c['admin'])->getJson('/api/v1/ad-detail?source=meta&ad=SAME-AD')->assertNotFound();
        // A platform the ad is not on is not found.
        $this->actingAs($a['admin'])->getJson('/api/v1/ad-detail?source=tiktok&ad=SAME-AD')->assertNotFound();
    }

    public function test_what_a_platform_does_not_give_is_not_provided_and_never_promised(): void
    {
        $x = AdMetricAvailability::for('google_ads');
        $this->assertSame('not_provided', $x['avg_watch_time']['state']);
        $this->assertSame('partial', $x['reach']['api']);
        foreach (AdMetricAvailability::for('landing_page') as $m) {
            $this->assertSame('not_provided', $m['state']);
        }
    }
}
