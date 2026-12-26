<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every ad-intelligence endpoint in one place: the same platform ids in a second workspace, with different numbers, change
 * nothing in the first, and a workspace without them sees nothing. (Each endpoint's own file proves its rules; this one proves the wall.)
 */
class AdEndpointsIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** @param  list<string>  $statuses  one lead each, in this workspace, on the same ids everywhere */
    private function plant(array $t, array $statuses, int $spend, string $attribution): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $statuses, $spend, $attribution) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            $s = AdSet::create(['campaign_id' => $c->id, 'external_id' => 'S1', 'name' => 'م', 'status' => 'active']);
            $cr = Creative::create(['platform' => 'meta', 'external_id' => 'CR1', 'name' => 'محتوى', 'format' => 'image']);
            $cr2 = Creative::create(['platform' => 'meta', 'external_id' => 'CR1b', 'name' => 'محتوى', 'format' => 'image']);
            $ad = Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'creative_id' => $cr->id, 'external_id' => 'A1', 'name' => 'ع', 'status' => 'active']);
            Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'creative_id' => $cr->id, 'external_id' => 'A2', 'name' => 'ع٢', 'status' => 'active']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'ad', 'campaign_id' => $c->id, 'ad_id' => $ad->id, 'date' => now()->toDateString(), 'spend_minor' => $spend, 'impressions' => 100, 'clicks' => 5, 'currency' => 'SAR']);
            foreach ($statuses as $st) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665068'.self::uniqueDigits(5), 'status' => $st, 'platform' => 'meta', 'campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1', 'campaign_ref_id' => $c->id, 'ad_set_ref_id' => $s->id, 'ad_ref_id' => $ad->id, 'assigned_to' => $t['admin']->id]);
                LeadAttribution::create(['lead_id' => $lead->id, 'status' => $attribution, 'window_days' => 30, 'is_current' => true, 'computed_at' => now()]);
            }
        });
    }

    /** @return array<string,mixed> */
    private function everything(array $t): array
    {
        $this->actingAs($t['admin']);
        $p = 'from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString();
        $d = 'date_from='.now()->subDay()->toDateString().'&date_to='.now()->addDay()->toDateString();
        $own = 'hier[source]=meta&hier[ad]=A1';

        return [
            'hierarchy' => $this->getJson("/api/v1/ad-hierarchy?level=campaign&{$own}&quality=1&{$d}")->assertOk()->json('data.rows'),
            'content' => $this->getJson("/api/v1/ad-hierarchy?level=content&{$own}&quality=1&{$d}")->assertOk()->json('data.rows'),
            'kpis' => collect($this->getJson("/api/v1/ad-kpis?level=ad&breakdown=1&{$p}")->assertOk()->json('data.rows'))->map(fn ($r) => ['n' => $r['external_id'], 'k' => $r['kpis']])->all(),
            'attribution' => $this->getJson("/api/v1/ad-attribution?source=meta&ad=A1&{$p}")->assertOk()->json('data.attribution'),
            'discovery' => $this->getJson('/api/v1/ad-discovery?days=30')->assertOk()->json('data'),
            'creatives' => $this->getJson('/api/v1/creatives')->assertOk()->json('data.creatives'),
            'leads' => (int) $this->getJson("/api/v1/leads?{$own}&{$d}&per_page=100")->assertOk()->json('meta.total'),
        ];
    }

    public function test_the_same_ids_with_other_numbers_in_a_second_workspace_change_nothing(): void
    {
        $a = $this->provisionTenant('Wall A');
        $this->plant($a, ['new', 'qualified', 'won'], 5000, 'verified');
        $before = $this->everything($a);

        $b = $this->provisionTenant('Wall B');
        $this->plant($b, ['won', 'won', 'lost', 'lost', 'lost', 'new', 'new'], 99999, 'inferred');

        $this->assertEquals($before, $this->everything($a), 'workspace B leaked into A');
        $this->assertSame(3, $before['leads']);
        $this->assertSame(7, $this->everything($b)['leads']); // and B sees its own
    }

    public function test_a_workspace_without_the_ads_sees_nothing_and_the_detail_is_not_found(): void
    {
        $a = $this->provisionTenant('Wall C');
        $this->plant($a, ['new'], 100, 'verified');
        $c = $this->provisionTenant('Wall D');

        $r = $this->everything($c);
        $this->assertSame(0, $r['leads']);
        $this->assertSame([], $r['kpis']);
        $this->assertSame([], $r['creatives']);
        $this->assertSame(0, $r['attribution']['unique']['count']);
        $this->assertNull($r['attribution']['registrations']);
        $this->assertSame(0, array_sum(array_column($r['hierarchy'], 'leads')));
        $this->actingAs($c['admin'])->getJson('/api/v1/ad-detail?source=meta&ad=A1')->assertNotFound();
    }
}
