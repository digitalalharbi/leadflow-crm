<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdBreakdownReader;
use App\Domain\Campaigns\AdBreakdownSyncer;
use App\Domain\Campaigns\AdPlatformRegistry;
use App\Models\AdAccount;
use App\Models\AdBreakdownSnapshot;
use App\Models\AdConnection;
use App\Models\Campaign;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Where and how delivery went, per platform, against faked replies (no credentials, synthetic ids). A figure a platform
 * does not report is stored as null and read as null, and one workspace never reads another's rows.
 */
class AdBreakdownSyncTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->a = $this->provisionTenant('Breakdown Alpha');
        $this->b = $this->provisionTenant('Breakdown Beta');
    }

    /** @return array{0: AdConnection, 1: AdAccount, 2: Campaign} */
    private function workspace(array $t, string $platform, string $account = 'acc-1', string $campaign = 'C1'): array
    {
        return $this->asTenant($t['tenant'], function () use ($platform, $account, $campaign) {
            $connection = AdConnection::create(['platform' => $platform, 'credentials' => ['access_token' => 'tok', 'developer_token' => 'dev', 'client_id' => 'cid', 'client_secret' => 'cs', 'refresh_token' => 'rt'], 'config' => [], 'mode' => 'live', 'is_active' => true]);
            $acct = AdAccount::forceCreate(['tenant_id' => app(TenantContext::class)->id(), 'platform' => $platform, 'external_id' => $account, 'currency' => 'SAR', 'status' => 'active']);
            $camp = Campaign::forceCreate(['tenant_id' => app(TenantContext::class)->id(), 'platform' => $platform, 'external_id' => $campaign, 'name' => 'Synthetic', 'origin' => 'sync']);

            return [$connection, $acct, $camp];
        });
    }

    private function sync(array $t, string $platform, AdConnection $c, AdAccount $acct): array
    {
        $day = CarbonImmutable::parse('2026-12-20');

        return $this->asTenant($t['tenant'], fn () => app(AdBreakdownSyncer::class)->run(app(AdPlatformRegistry::class)->get($platform), $c, $acct, $day, $day));
    }

    private function read(array $t, Campaign $campaign, string $dimension): array
    {
        $day = CarbonImmutable::parse('2026-12-20');

        return $this->asTenant($t['tenant'], fn () => app(AdBreakdownReader::class)->forCampaign($campaign, $dimension, $day, $day));
    }

    public function test_meta_stores_country_placement_device_and_video_and_leaves_what_it_did_not_say_empty(): void
    {
        Http::fake(function ($request) {
            $q = $request->data();
            $row = ['campaign_id' => 'C1', 'date_start' => '2026-12-20', 'spend' => '12.50', 'impressions' => '1000', 'clicks' => '40', 'actions' => [['action_type' => 'lead', 'value' => '3']], 'account_currency' => 'SAR'];

            return Http::response(['data' => [match ($q['breakdowns'] ?? 'video') {
                'country' => $row + ['country' => 'SA'],
                'publisher_platform,platform_position' => $row + ['publisher_platform' => 'instagram', 'platform_position' => 'story'],
                'device_platform' => $row + ['device_platform' => 'mobile_app'],
                default => ['campaign_id' => 'C1', 'date_start' => '2026-12-20', 'video_play_actions' => [['action_type' => 'video_view', 'value' => '500']], 'account_currency' => 'SAR'],
            }]]);
        });
        [$c, $acct, $camp] = $this->workspace($this->a, 'meta');

        $this->assertSame(4, $this->sync($this->a, 'meta', $c, $acct)['rows']);

        $geo = $this->read($this->a, $camp, 'geo')['rows'][0];
        $this->assertSame(['SA', 1250, 1000, 40, 3], [$geo['value'], $geo['spend_minor'], $geo['impressions'], $geo['clicks'], $geo['leads']]);
        $this->assertNull($geo['video_views']);
        $this->assertSame('instagram/story', $this->read($this->a, $camp, 'placement')['rows'][0]['value']);
        $video = $this->read($this->a, $camp, 'video')['rows'][0];
        $this->assertSame(500, $video['video_views']);
        $this->assertNull($video['video_completed'], 'a completion count Meta did not send is a dash, not zero');
        $this->assertNull($video['spend_minor']);
    }

    public function test_the_same_day_read_twice_is_one_row(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [['campaign_id' => 'C1', 'date_start' => '2026-12-20', 'country' => 'SA', 'impressions' => '10']]])]);
        [$c, $acct] = $this->workspace($this->a, 'meta');

        $this->sync($this->a, 'meta', $c, $acct);
        $this->sync($this->a, 'meta', $c, $acct);

        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => AdBreakdownSnapshot::where('dimension', 'geo')->count()));
    }

    public function test_tiktok_reads_audience_reports_and_video(): void
    {
        Http::fake(function ($request) {
            $q = $request->data();
            $dims = json_decode($q['dimensions'] ?? '[]', true);
            $metrics = ['spend' => '2.00', 'impressions' => '300', 'clicks' => '9', 'conversion' => '1'];
            $list = match (true) {
                in_array('country_code', $dims, true) => [['dimensions' => ['campaign_id' => 'C1', 'country_code' => 'SA', 'stat_time_day' => '2026-12-20 00:00:00'], 'metrics' => $metrics]],
                in_array('placement', $dims, true) => [['dimensions' => ['campaign_id' => 'C1', 'placement' => 'PLACEMENT_TIKTOK', 'stat_time_day' => '2026-12-20 00:00:00'], 'metrics' => $metrics]],
                in_array('platform', $dims, true) => [['dimensions' => ['campaign_id' => 'C1', 'platform' => 'ANDROID', 'stat_time_day' => '2026-12-20 00:00:00'], 'metrics' => $metrics]],
                default => [['dimensions' => ['campaign_id' => 'C1', 'stat_time_day' => '2026-12-20 00:00:00'], 'metrics' => ['video_play_actions' => '700', 'video_views_p100' => '90']]],
            };

            return Http::response(['code' => 0, 'data' => ['list' => $list, 'page_info' => ['total_page' => 1]]]);
        });
        [$c, $acct, $camp] = $this->workspace($this->a, 'tiktok');

        $this->assertSame(4, $this->sync($this->a, 'tiktok', $c, $acct)['rows']);
        $this->assertSame(200, $this->read($this->a, $camp, 'device')['rows'][0]['spend_minor']);
        $video = $this->read($this->a, $camp, 'video')['rows'][0];
        $this->assertSame([700, 90], [$video['video_views'], $video['video_completed']]);
    }

    public function test_snapchat_offers_no_placement_so_the_screen_has_nothing_to_show_rather_than_zero(): void
    {
        $stat = fn (array $extra) => ['timeseries_stats' => [['timeseries_stat' => ['breakdown_stats' => ['campaign' => [['id' => 'C1'] + $extra]]]]]];
        Http::fake(function ($request) use ($stat) {
            $q = $request->data();

            if (($q['dimension'] ?? '') === 'GEO' || ($q['dimension'] ?? '') === 'DEVICE') {
                $slice = ($q['dimension'] === 'GEO') ? ['country' => 'sa'] : ['operating_system' => 'ANDROID'];

                return Http::response($stat(['dimension_stats' => [$slice + ['timeseries' => [['start_time' => '2026-12-20T00:00:00Z', 'stats' => ['impressions' => 40, 'swipes' => 2, 'spend' => 5000000]]]]]]));
            }

            return Http::response($stat(['timeseries' => [['start_time' => '2026-12-20T00:00:00Z', 'stats' => ['video_views' => 60]]]]));
        });
        [$c, $acct, $camp] = $this->workspace($this->a, 'snapchat');

        $this->assertSame(3, $this->sync($this->a, 'snapchat', $c, $acct)['rows']);
        $this->assertSame([], $this->read($this->a, $camp, 'placement')['rows']);
        $this->assertFalse($this->read($this->a, $camp, 'placement')['offered']);
        $this->assertSame(500, $this->read($this->a, $camp, 'geo')['rows'][0]['spend_minor']);
        $this->assertNull($this->read($this->a, $camp, 'video')['rows'][0]['video_completed']);
    }

    public function test_google_reads_geography_device_network_and_video_views(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'oauth2.googleapis.com')) {
                return Http::response(['access_token' => 'g-tok']);
            }

            $gaql = (string) $request->data()['query'];
            $m = ['costMicros' => '3000000', 'impressions' => '200', 'clicks' => '8', 'conversions' => 2.0];
            $row = match (true) {
                str_contains($gaql, 'geographic_view') => ['geographicView' => ['countryCriterionId' => '2682']],
                str_contains($gaql, 'segments.device') => ['segments' => ['device' => 'MOBILE', 'date' => '2026-12-20']],
                str_contains($gaql, 'ad_network_type') => ['segments' => ['adNetworkType' => 'YOUTUBE_WATCH', 'date' => '2026-12-20']],
                default => ['segments' => ['date' => '2026-12-20'], 'metrics' => ['videoViews' => '99']],
            };
            $row['campaign'] = ['id' => 'C1'];
            $row['segments']['date'] = '2026-12-20';
            $row['metrics'] ??= $m;

            return Http::response([['results' => [$row]]]);
        });
        [$c, $acct, $camp] = $this->workspace($this->a, 'google_ads');

        $this->assertSame(4, $this->sync($this->a, 'google_ads', $c, $acct)['rows']);
        $this->assertSame(300, $this->read($this->a, $camp, 'geo')['rows'][0]['spend_minor']);
        $this->assertSame('YOUTUBE_WATCH', $this->read($this->a, $camp, 'placement')['rows'][0]['value']);
        $this->assertSame(99, $this->read($this->a, $camp, 'video')['rows'][0]['video_views']);
    }

    public function test_one_workspace_never_reads_another_workspaces_breakdown_and_the_endpoint_answers_404(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [['campaign_id' => 'C1', 'date_start' => '2026-12-20', 'country' => 'SA', 'impressions' => '10']]])]);
        [$c, $acct, $campA] = $this->workspace($this->a, 'meta');
        $this->workspace($this->b, 'meta', 'acc-2', 'C1');
        $this->sync($this->a, 'meta', $c, $acct);

        $this->assertCount(1, $this->read($this->a, $campA, 'geo')['rows']);
        $this->assertSame([], $this->read($this->b, $campA, 'geo')['rows'], 'B reading A campaign through the scope finds nothing');

        $this->actingAs($this->b['admin'])->getJson("/api/v1/campaigns/{$campA->uuid}/breakdowns?dimension=geo&date_from=2026-12-20&date_to=2026-12-20")->assertNotFound();
        app('auth')->forgetGuards();
        $this->actingAs($this->a['admin'])->getJson("/api/v1/campaigns/{$campA->uuid}/breakdowns?dimension=geo&date_from=2026-12-20&date_to=2026-12-20")
            ->assertOk()->assertJsonPath('data.rows.0.value', 'SA')->assertJsonPath('data.rows.0.video_views', null);
        $this->actingAs($this->a['admin'])->getJson("/api/v1/campaigns/{$campA->uuid}/breakdowns?dimension=nope")->assertStatus(422);
    }
}
