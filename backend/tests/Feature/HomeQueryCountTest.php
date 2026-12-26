<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The operations home answers in a fixed number of queries however many campaigns, partners and
 * platforms the workspace has. It used to read the integration and the ad connection once per
 * platform, and build the tracking picture twice.
 */
class HomeQueryCountTest extends TestCase
{
    use RefreshDatabase;

    /** More than this on a small workspace means a per-row or per-platform lookup came back. */
    private const CEILING = 80;

    private function grow(array $t, int $campaigns): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $campaigns) {
            foreach (range(1, $campaigns) as $i) {
                $c = Campaign::create(['platform' => 'meta', 'name' => "حملة $i", 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
                MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 1000 * $i, 'currency' => 'SAR']);
                $p = Partner::create(['name' => "وسيط $i", 'type' => 'broker', 'commission_percent' => 2]);
                foreach (range(1, 3) as $j) {
                    $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'contacted', 'assigned_to' => $t['admin']->id]);
                    DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $c->id, 'platform' => 'meta', 'partner_id' => $p->id, 'created_at' => now()->subDay()]);
                }
            }
        });
    }

    private function queries(array $t): array
    {
        $this->actingAs($t['admin']);
        $this->getJson('/api/v1/dashboard/home')->assertOk(); // warm: permission and plan lookups cached per process
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = $this->getJson('/api/v1/dashboard/home')->assertOk()->json('data');
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$n, $data];
    }

    public function test_the_number_of_queries_does_not_grow_with_the_workspace(): void
    {
        $a = $this->provisionTenant('Small Co');
        $b = $this->provisionTenant('Big Co');

        $this->grow($a, 2);
        [$small] = $this->queries($a);

        $this->grow($a, 6);
        [$large, $data] = $this->queries($a);

        $this->assertSame($small, $large, 'the home must not query once per campaign, partner or platform');
        $this->assertLessThanOrEqual(self::CEILING, $large);

        // Isolation between workspaces: a second company's campaigns change nothing in this one.
        $this->grow($b, 5);
        [$again, $after] = $this->queries($a);
        $this->assertSame($large, $again);
        $this->assertSame($data['campaign_health']['total'], $after['campaign_health']['total']);
        $this->assertSame(8, $after['campaign_health']['total']);
    }
}
