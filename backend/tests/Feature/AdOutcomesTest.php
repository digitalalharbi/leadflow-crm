<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An ad's leads carried to the end: contacted, qualified, opportunity, visit, reservation, sale, and what each cost — a dash where nothing arrived. */
class AdOutcomesTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(array $t, string $ext, int $spend, array $statuses): Campaign
    {
        return $this->asTenant($t['tenant'], function () use ($t, $ext, $spend, $statuses) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => $ext, 'name' => 'حملة '.$ext, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->toDateString(), 'spend_minor' => $spend, 'impressions' => 1000, 'clicks' => 50, 'leads' => 1, 'currency' => 'SAR']);
            foreach ($statuses as $status) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665064'.self::uniqueDigits(5), 'status' => $status, 'platform' => 'meta', 'campaign_id' => $ext, 'campaign_ref_id' => $c->id, 'assigned_to' => $t['admin']->id]);
            }

            return $c;
        });
    }

    private function rows(array $t): array
    {
        return collect($this->actingAs($t['admin'])->getJson('/api/v1/ad-kpis?level=campaign&from='.now()->subDay()->toDateString().'&to='.now()->toDateString())->assertOk()->json('data.rows'))->keyBy('external_id')->all();
    }

    public function test_the_steps_after_the_lead_carry_their_cost_and_a_dash_when_nothing_arrived(): void
    {
        $a = $this->provisionTenant('Outcome A');
        $this->campaign($a, 'with', 100000, ['new', 'qualified', 'won', 'lost']);
        $this->campaign($a, 'empty', 50000, []);

        $rows = $this->rows($a);
        $with = $rows['with']['kpis'];

        $this->assertSame(4, $with['leads']['value']);
        $this->assertSame(1, $with['won']['value']);
        $this->assertEquals(1000.0, $with['cost_per_won']['value']);
        $this->assertGreaterThanOrEqual(1, $with['opportunities']['value']);
        $this->assertNotNull($with['cost_per_opportunity']['value']);

        $empty = $rows['empty']['kpis'];
        foreach (['contacted', 'opportunities', 'visits', 'reservations', 'won'] as $key) {
            $this->assertNull($empty[$key]['value'], $key.' is a dash, not zero, when no lead arrived');
            $this->assertSame('no_leads', $empty[$key]['reason']);
        }
        $this->assertNull($empty['cost_per_won']['value']);
    }

    public function test_another_workspace_with_the_same_campaign_id_changes_nothing(): void
    {
        $a = $this->provisionTenant('Outcome A');
        $b = $this->provisionTenant('Outcome B');
        $this->campaign($a, 'same', 100000, ['new', 'won']);
        $this->campaign($b, 'same', 999999, ['won', 'won', 'won']);

        $mine = $this->rows($a)['same']['kpis'];

        $this->assertSame(2, $mine['leads']['value']);
        $this->assertSame(1, $mine['won']['value']);
        $this->assertEquals(1000.0, $mine['spend']['value']);
        $this->assertCount(1, $this->rows($a));
    }

    public function test_quality_columns_lost_not_reached_and_rate_with_a_dash_when_empty(): void
    {
        $a = $this->provisionTenant('Quality A');
        $this->campaign($a, 'q', 100000, ['new', 'qualified', 'lost', 'lost']);
        $this->campaign($a, 'none', 10000, []);

        $rows = $this->rows($a);
        $q = $rows['q']['kpis'];
        $this->assertSame(2, $q['lost']['value']);
        $this->assertSame(0, $q['not_reached']['value']);
        $this->assertEquals(25.0, $q['qualified_rate']['value']);

        $none = $rows['none']['kpis'];
        foreach (['lost', 'not_reached', 'qualified_rate'] as $key) {
            $this->assertNull($none[$key]['value']);
            $this->assertSame('no_leads', $none[$key]['reason']);
        }
    }
}
