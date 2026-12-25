<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The content (ads) and site (tracking links) sections: they carry what came in through each, the cost of an ad
 * leaves with the cost section, a report cut to one project carries no ad list, and another workspace's ads and
 * links never appear.
 */
class ReportContentSiteTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Content A');
        $this->b = $this->provisionTenant('Content B');
    }

    private function seedWork(array $t, string $ad, string $link): void
    {
        $this->asTenant($t['tenant'], function () use ($ad, $link) {
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => 'c'.self::uniqueDigits(4), 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active']);
            $row = Ad::create(['campaign_id' => $campaign->id, 'external_id' => 'a'.self::uniqueDigits(4), 'name' => $ad]);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $campaign->id, 'ad_id' => $row->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 90_000, 'impressions' => 1000, 'clicks' => 50, 'currency' => 'SAR']);
            $tracking = TrackingLink::create(['token' => 'cs'.random_int(100000, 999999), 'name' => $link, 'channel' => 'qr', 'destination_url' => 'https://x.example/']);
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665530'.self::uniqueDigits(5), 'status' => 'new']);
            DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $row->id, 'first_touch_link_id' => $tracking->id, 'created_at' => now()->subDay()]);
        });
    }

    private function open(array $t, array $layout, array $extra = []): array
    {
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'محتوى', 'template' => 'executive', 'layout' => $layout] + $extra)->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    public function test_ads_and_links_come_with_what_they_brought_and_cost_only_with_the_cost_section(): void
    {
        $this->seedWork($this->a, 'إعلان أ', 'رابط أ');

        $free = $this->open($this->a, [['key' => 'content', 'on' => true], ['key' => 'site', 'on' => true]]);
        $this->assertSame('إعلان أ', $free['content'][0]['name']);
        $this->assertSame(1, $free['content'][0]['leads']);
        $this->assertArrayNotHasKey('spend', $free['content'][0]);
        $this->assertArrayNotHasKey('cpql', $free['content'][0]);
        $this->assertSame('رابط أ', $free['site'][0]['name']);
        $this->assertSame(1, $free['site'][0]['leads']);

        $paid = $this->open($this->a, [['key' => 'kpi_cost', 'on' => true], ['key' => 'content', 'on' => true]]);
        $this->assertArrayHasKey('spend', $paid['content'][0]);
    }

    public function test_company_b_ads_and_links_never_appear_in_company_a_report(): void
    {
        $this->seedWork($this->a, 'إعلان أ', 'رابط أ');
        $this->seedWork($this->b, 'إعلان سري ب', 'رابط سري ب');

        $text = json_encode($this->open($this->a, [['key' => 'content', 'on' => true], ['key' => 'site', 'on' => true]]), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('سري', $text);
        $this->assertStringContainsString('إعلان أ', $text);
    }
}
