<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The analytics endpoints answer in a number of queries that does not grow with the workspace's rows. Each is measured on a small
 * and a bigger workspace; a per-row lookup coming back shows as growth.
 */
class AnalyticsEndpointsQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    /** Each endpoint and the most queries it may take (measured, with a little room). */
    private const ENDPOINTS = [
        '/api/v1/dashboard' => 28, '/api/v1/dashboard/command' => 33, '/api/v1/dashboard/manager' => 30, '/api/v1/dashboard/journey' => 12, '/api/v1/dashboard/ops' => 40,
        '/api/v1/kpis' => 13, '/api/v1/analytics/breakdown?dimension=platform' => 6, '/api/v1/analytics/breakdown?dimension=status&by=platform' => 6,
    ];

    private function grow(array $t, int $campaigns): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $campaigns) {
            foreach (range(1, $campaigns) as $i) {
                $c = Campaign::create(['platform' => 'meta', 'name' => "حملة $i", 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
                MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 1000 * $i, 'currency' => 'SAR']);
                foreach (range(1, 3) as $j) {
                    $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => $j === 1 ? 'won' : 'contacted', 'assigned_to' => $t['admin']->id]);
                    DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $c->id, 'platform' => ['meta', 'tiktok', 'snapchat'][$j - 1], 'created_at' => now()->subDay()]);
                }
            }
        });
    }

    private function queriesFor(array $t, string $url): int
    {
        $this->actingAs($t['admin']);
        $this->getJson($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    public function test_no_analytics_endpoint_grows_with_the_workspace(): void
    {
        $small = $this->provisionTenant('Budget Small');
        $big = $this->provisionTenant('Budget Big');
        $this->grow($small, 2);
        $this->grow($big, 12);

        $report = [];
        foreach (self::ENDPOINTS as $url => $ceiling) {
            $a = $this->queriesFor($small, $url);
            $b = $this->queriesFor($big, $url);
            $report[$url] = [$a, $b];
            $this->assertLessThanOrEqual($ceiling, $b, "{$url} takes more queries than it did");
        }

        foreach ($report as $url => [$a, $b]) {
            $this->assertSame($a, $b, "{$url} grows with the workspace ({$a} -> {$b})");
        }
    }
}
