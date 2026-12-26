<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The phone ad line opens the leads behind one step of the chain: campaign, ad set or ad by the platform's own id, never across workspaces. */
class LeadAdChainFilterTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $ids): void
    {
        $this->asTenant($t['tenant'], fn () => Lead::create($ids + ['full_name' => 'ع', 'phone_normalized' => '+9665068'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta', 'assigned_to' => $t['admin']->id]));
    }

    public function test_each_step_filters_by_its_id_and_another_workspace_with_the_same_ids_is_invisible(): void
    {
        $a = $this->provisionTenant('Chain A');
        $b = $this->provisionTenant('Chain B');
        $this->lead($a, ['campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1']);
        $this->lead($a, ['campaign_id' => 'C1', 'adset_id' => 'S2', 'ad_id' => 'A2']);
        $this->lead($b, ['campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1']);
        $this->lead($b, ['campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1']);

        $get = fn (string $q) => $this->actingAs($a['admin'])->getJson('/api/v1/leads?'.$q)->assertOk();

        $this->assertSame(2, $get('campaign_id=C1')->json('meta.total'));
        $this->assertSame(1, $get('adset_id=S1')->json('meta.total'));
        $this->assertSame(1, $get('ad_id=A2')->json('meta.total'));
        $uuid = $get('adset_id=S1')->json('data.0.id');
        $row = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$uuid}")->assertOk()->json('data.lead');
        $this->assertSame(['S1', 'A1'], [$row['adset_id'], $row['ad_id']]);
    }
}
