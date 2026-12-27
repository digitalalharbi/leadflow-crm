<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Reach, frequency and video figures: stored only as reported, absent is null (never 0), reach is never summed.
 *
 * Tenant isolation: `test_another_workspaces_snapshots_never_reach_this_workspaces_ad`.
 */
class AssetMetricsTest extends TestCase
{
    use RefreshDatabase;

    private function ad(array $t, string $n): Ad
    {
        return $this->asTenant($t['tenant'], function () use ($n) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'c'.$n, 'name' => $n, 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);

            return Ad::create(['campaign_id' => $c->id, 'external_id' => 'a'.$n, 'name' => $n, 'status' => 'active']);
        });
    }

    private function snap(array $t, Ad $ad, int $daysAgo, array $extra = []): void
    {
        $this->asTenant($t['tenant'], fn () => MetricSnapshot::create($extra + ['campaign_id' => $ad->campaign_id, 'ad_id' => $ad->id, 'platform' => 'meta', 'level' => 'ad', 'date' => now()->subDays($daysAgo)->toDateString(), 'spend_minor' => 100, 'impressions' => 10, 'clicks' => 1, 'currency' => 'SAR']));
    }

    private function row(array $t, Ad $ad): ?array
    {
        return collect($this->actingAs($t['admin'])->getJson('/api/v1/creatives')->assertOk()->json('data.creatives'))->firstWhere('id', $ad->uuid);
    }

    public function test_the_columns_are_additive_nullable_and_reversible(): void
    {
        foreach (['reach', 'frequency', 'video_views', 'video_p25', 'video_p50', 'video_p75', 'video_p100', 'video_avg_watch_seconds'] as $c) {
            $this->assertTrue(Schema::hasColumn('metric_snapshots', $c), $c);
        }

        $t = $this->provisionTenant('Metrics Null');
        $ad = $this->ad($t, 'plain');
        $this->snap($t, $ad, 1);

        $this->assertNull(MetricSnapshot::withoutGlobalScopes()->where('ad_id', $ad->id)->first()->reach);

        $migration = require base_path('database/migrations/2027_01_01_100000_add_reach_and_video_metrics_to_metric_snapshots.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('metric_snapshots', 'reach'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('metric_snapshots', 'reach'));
    }

    public function test_an_ad_the_platform_gave_no_reach_or_video_shows_none_not_zero(): void
    {
        $t = $this->provisionTenant('Metrics Absent');
        $ad = $this->ad($t, 'none');
        $this->snap($t, $ad, 1);

        $row = $this->row($t, $ad);

        $this->assertNull($row['reach']);
        $this->assertNull($row['video']);
    }

    public function test_video_counts_add_up_over_days_and_reach_is_the_latest_day_not_a_sum(): void
    {
        $t = $this->provisionTenant('Metrics Sum');
        $ad = $this->ad($t, 'vid');
        $this->snap($t, $ad, 3, ['reach' => 900, 'frequency' => 1.5, 'video_views' => 100, 'video_p25' => 60, 'video_p100' => 10]);
        $this->snap($t, $ad, 1, ['reach' => 700, 'frequency' => 2.0, 'video_views' => 50, 'video_p25' => 30, 'video_p100' => 0]);

        $row = $this->row($t, $ad);

        $this->assertSame(150, $row['video']['views']);
        $this->assertSame(90, $row['video']['p25']);
        $this->assertSame(10, $row['video']['p100']);
        $this->assertNull($row['video']['p50']);
        $this->assertSame(700, $row['reach']['value']);
        $this->assertEquals(2.0, $row['reach']['frequency']);
    }

    public function test_another_workspaces_snapshots_never_reach_this_workspaces_ad(): void
    {
        $a = $this->provisionTenant('Metrics A');
        $b = $this->provisionTenant('Metrics B');
        $mine = $this->ad($a, 'mine');
        $theirs = $this->ad($b, 'theirs');
        $this->snap($a, $mine, 1);
        $this->snap($b, $theirs, 1, ['reach' => 5000, 'video_views' => 9999]);

        $this->assertNull($this->row($a, $mine)['reach']);
        $this->assertNull($this->row($a, $theirs));
    }
}
