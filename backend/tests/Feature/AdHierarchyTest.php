<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadSourceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The chain by the platform's own ids: each row's number is the length of the list it opens, an absent step is a dash with
 * its reason (never zero), and another workspace's leads on the very same campaign id change nothing.
 */
class AdHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $attrs, bool $event = true): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $attrs, $event) {
            $lead = Lead::create($attrs + ['full_name' => 'ع', 'phone_normalized' => '+9665062'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $t['admin']->id]);
            $event && LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => $attrs['platform'] ?? 'meta', 'provider_lead_id' => 'pl-'.$lead->id, 'received_at' => now(), 'was_duplicate' => false]);

            return $lead;
        });
    }

    public function test_rows_equal_their_lists_show_absent_steps_apart_and_ignore_another_workspace(): void
    {
        $a = $this->provisionTenant('Hier A');
        $b = $this->provisionTenant('Hier B');

        $this->lead($a, ['platform' => 'meta', 'campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1', 'form_id' => 'F1']);
        $this->lead($a, ['platform' => 'facebook', 'campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A2']);
        $this->lead($a, ['platform' => 'meta', 'campaign_id' => 'C2']);
        $this->lead($a, ['platform' => 'linkedin', 'campaign_id' => 'L1', 'ad_id' => 'LA'], false);
        // Another workspace, the same ids.
        $this->lead($b, ['platform' => 'meta', 'campaign_id' => 'C1', 'adset_id' => 'S1', 'ad_id' => 'A1']);
        $this->lead($b, ['platform' => 'meta', 'campaign_id' => 'C1']);

        $this->actingAs($a['admin']);
        $rows = $this->getJson('/api/v1/ad-hierarchy?level=campaign&hier[source]=meta')->assertOk()->json('data.rows');
        $by = collect($rows)->keyBy('id');
        $this->assertSame(2, $by['C1']['leads']);
        $this->assertSame(1, $by['C2']['leads']);
        $this->assertSame(2, $by['C1']['registrations']);

        foreach ($rows as $r) {
            $q = parse_url($r['href'], PHP_URL_QUERY);
            $this->assertSame($r['leads'], (int) $this->getJson('/api/v1/leads?'.$q.'&per_page=100')->assertOk()->json('meta.total'), "{$r['id']} is not its list");
        }

        // Ad sets under C1: S1 holds two, and the lead with none is a "missing" row (Meta can give it), not a zero.
        $sets = $this->getJson('/api/v1/ad-hierarchy?level=ad_set&hier[source]=meta&hier[campaign]=C2')->assertOk()->json('data.rows');
        $this->assertNull($sets[0]['id']);
        $this->assertSame('missing', $sets[0]['state']);

        // LinkedIn never gives an ad set: unavailable, and a lead with no event has no registration figure.
        $li = $this->getJson('/api/v1/ad-hierarchy?level=ad_set&hier[source]=linkedin')->assertOk()->json('data.rows');
        $this->assertSame('unavailable', $li[0]['state']);
        $this->assertNull($li[0]['registrations']);
        $acc = $this->getJson('/api/v1/ad-hierarchy?level=account&hier[source]=meta')->assertOk()->json('data.rows');
        $this->assertSame('needs_connection', $acc[0]['state']);

        // The registrations never carry a name or phone.
        $reg = $this->getJson('/api/v1/ad-hierarchy?level=registration&hier[source]=meta')->assertOk()->json('data.rows');
        $this->assertCount(3, $reg);
        $this->assertStringNotContainsString('+966', json_encode($reg));

        // Workspace B sees only its own two.
        $this->actingAs($b['admin']);
        $this->assertSame(2, collect($this->getJson('/api/v1/ad-hierarchy?level=campaign&hier[source]=meta')->json('data.rows'))->keyBy('id')['C1']['leads']);
    }

    public function test_one_leads_chain_names_native_ids_and_another_workspace_gets_not_found(): void
    {
        $a = $this->provisionTenant('Chain A');
        $b = $this->provisionTenant('Chain B');
        $lead = $this->lead($a, ['platform' => 'tiktok', 'campaign_id' => 'TC', 'ad_id' => 'TA']);

        $chain = collect($this->actingAs($a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/ad-chain")->assertOk()->json('data.chain'))->keyBy('level');
        $this->assertSame('TC', $chain['campaign']['id']);
        $this->assertSame('native', $chain['ad']['state']);
        $this->assertNull($chain['ad_set']['id']);
        $this->assertSame('missing', $chain['ad_set']['state']);
        $this->assertSame('needs_connection', $chain['content']['state']);

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/ad-chain")->assertNotFound();
    }
}
