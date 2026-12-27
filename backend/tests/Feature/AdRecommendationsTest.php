<?php

namespace Tests\Feature;

use App\Domain\Access\AccessResolver;
use App\Domain\Access\Permissions;
use App\Domain\Campaigns\AdRecommendations;
use App\Enums\Role;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\PermissionRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Per-ad advice: reason, evidence, confidence; silent without evidence; never changes anything.
 *
 * Tenant isolation: `test_another_workspaces_ads_and_leads_never_reach_this_workspaces_advice`.
 */
class AdRecommendationsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function ad(array $t, string $name, int $qualified, int $other, ?int $spend = 10000): Ad
    {
        return $this->asTenant($t['tenant'], function () use ($name, $qualified, $other, $spend) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'c-'.$name, 'name' => $name, 'origin' => 'sync', 'status' => 'active', 'currency' => 'SAR']);
            $ad = Ad::create(['campaign_id' => $c->id, 'external_id' => 'a-'.$name, 'name' => $name, 'status' => 'active']);
            if ($spend !== null) {
                MetricSnapshot::create(['campaign_id' => $c->id, 'ad_id' => $ad->id, 'platform' => 'meta', 'level' => 'ad', 'date' => now()->toDateString(), 'spend_minor' => $spend, 'impressions' => 100, 'clicks' => 5, 'currency' => 'SAR']);
            }
            foreach (array_merge(array_fill(0, $qualified, 'qualified'), array_fill(0, $other, 'new')) as $status) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665088'.str_pad((string) (++$this->seq), 5, '0', STR_PAD_LEFT), 'status' => $status]);
                DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $ad->id, 'campaign_ref_id' => $c->id]);
            }

            return $ad;
        });
    }

    private function advice(array $t): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/campaigns/advice')->assertOk()->json('data.ad_recommendations');
    }

    public function test_a_noisy_ad_with_enough_leads_gets_a_reason_evidence_and_a_confidence(): void
    {
        $t = $this->provisionTenant('Reco A');
        $this->ad($t, 'good', 12, 0);
        $bad = $this->ad($t, 'bad', 1, 14);

        $row = collect($this->advice($t))->firstWhere('ad.id', $bad->uuid);

        $this->assertSame('low_quality', $row['reason']);
        $this->assertSame('medium', $row['confidence']);
        $this->assertContains('leads', array_column($row['evidence'], 'key'));
        $this->assertStringContainsString('ad_ref='.$bad->uuid, $row['href']);
    }

    public function test_few_leads_and_unmeasured_ads_stay_silent(): void
    {
        $t = $this->provisionTenant('Reco B');
        $this->ad($t, 'good', 12, 0);
        $this->ad($t, 'tiny', 0, 4);
        $this->ad($t, 'nospend', 0, 0, null);

        $this->assertSame([], collect($this->advice($t))->whereIn('ad.name', ['tiny', 'nospend'])->values()->all());
    }

    public function test_spend_with_leads_and_none_qualified_is_named_and_carries_the_spend(): void
    {
        $t = $this->provisionTenant('Reco C');
        $this->ad($t, 'good', 12, 0);
        $x = $this->ad($t, 'dead', 0, 11);

        $row = collect($this->advice($t))->firstWhere('ad.id', $x->uuid);

        $this->assertSame('spend_without_qualified', $row['reason']);
        $this->assertContains('spend', array_column($row['evidence'], 'key'));
    }

    public function test_confidence_follows_the_sample(): void
    {
        $r = new AdRecommendations;
        $mk = fn (int $n) => [['id' => 'x', 'name' => 'x', 'status' => 'active', 'platform' => 'meta', 'leads' => $n, 'qualified' => 0, 'spend' => 10.0, 'fatigue' => null, 'impressions' => 0],
            ['id' => 'y', 'name' => 'y', 'status' => 'active', 'platform' => 'meta', 'leads' => 100, 'qualified' => 90, 'spend' => 10.0, 'fatigue' => null, 'impressions' => 0]];

        $this->assertSame('medium', $r->for($mk(10))[0]['confidence']);
        $this->assertSame('high', $r->for($mk(30))[0]['confidence']);
    }

    public function test_another_workspaces_ads_and_leads_never_reach_this_workspaces_advice(): void
    {
        $a = $this->provisionTenant('Reco Iso A');
        $b = $this->provisionTenant('Reco Iso B');
        $this->ad($a, 'good', 12, 0);
        $theirs = $this->ad($b, 'theirbad', 0, 20);

        $mine = $this->advice($a);

        $this->assertNotContains($theirs->uuid, array_column(array_column($mine, 'ad'), 'id'));
        $this->assertCount(1, collect($this->advice($b))->where('ad.id', $theirs->uuid));
    }

    public function test_a_person_who_may_not_see_spend_gets_the_advice_without_the_cost(): void
    {
        $t = $this->provisionTenant('Reco Spend');
        $this->ad($t, 'good', 12, 0);
        $x = $this->ad($t, 'dead', 0, 11);

        $admin = collect($this->advice($t))->firstWhere('ad.id', $x->uuid);
        $this->assertContains('spend', array_column($admin['evidence'], 'key'));

        // The workspace takes spend away from managers: they still get the advice, without the cost.
        $manager = $this->makeUser($t['tenant'], Role::Manager);
        $this->asTenant($t['tenant'], fn () => PermissionRule::create(['layer' => 'role', 'role_key' => 'manager', 'permission' => 'spend.view', 'effect' => 'deny']));
        AccessResolver::flush();
        $this->assertContains('spend', Permissions::hiddenData($manager->fresh()));

        $row = collect($this->actingAs($manager->fresh())->getJson('/api/v1/campaigns/advice')->assertOk()->json('data.ad_recommendations'))->firstWhere('ad.id', $x->uuid);
        $this->assertSame('spend_without_qualified', $row['reason']);
        $this->assertNotContains('spend', array_column($row['evidence'], 'key'));
        $this->assertStringNotContainsString('10000', json_encode($row));
    }

    public function test_reading_the_advice_changes_nothing(): void
    {
        $t = $this->provisionTenant('Reco ReadOnly');
        $this->ad($t, 'good', 12, 0);
        $this->ad($t, 'dead', 0, 11);
        $tables = ['leads', 'ads', 'campaigns', 'recommended_actions', 'metric_snapshots', 'audit_logs'];
        $count = fn () => array_map(fn ($tb) => DB::table($tb)->count(), $tables);

        $before = $count();
        $this->advice($t);
        $this->advice($t);

        $this->assertSame($before, $count());
    }

    public function test_an_absent_figure_is_never_written_as_zero_in_the_evidence(): void
    {
        $r = new AdRecommendations;
        $ad = ['id' => 'x', 'name' => 'x', 'status' => 'active', 'platform' => 'meta', 'leads' => 0, 'qualified' => 0, 'spend' => null, 'fatigue' => 70, 'impressions' => null];

        $row = $r->for([$ad])[0];

        $this->assertSame('fatigue', $row['reason']);
        $this->assertNotContains('impressions', array_column($row['evidence'], 'key'));
        $this->assertSame('low', $row['confidence']);
        $this->assertSame([], $r->for([['fatigue' => null, 'spend' => null] + $ad]), 'an ad nobody measured is not bad');
    }

    public function test_the_leads_in_the_evidence_equal_the_list_the_advice_opens(): void
    {
        $t = $this->provisionTenant('Reco List');
        $this->ad($t, 'good', 12, 0);
        $bad = $this->ad($t, 'bad', 1, 14);
        $this->ad($t, 'other', 0, 3);

        $row = collect($this->advice($t))->firstWhere('ad.id', $bad->uuid);
        $evidence = collect($row['evidence'])->pluck('value', 'key');

        $list = $this->actingAs($t['admin'])->getJson('/api/v1'.$row['href'])->assertOk();
        $this->assertSame((int) $evidence['leads'], $list->json('meta.total'), 'the number is the list it opens');
        $this->assertSame(15, $list->json('meta.total'));
    }
}
