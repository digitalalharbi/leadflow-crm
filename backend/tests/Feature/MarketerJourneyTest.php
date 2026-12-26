<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The marketing manager's journey in one test: a source (snap and snapchat are one), down to its campaign and its ad, the
 * quality of what each brought, the sales that came of it, and the list each number opens, all from the funnel's own rule.
 * Isolation: another workspace's leads on the same platform and campaign names change none of the first one's numbers.
 */
class MarketerJourneyTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $attributes): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل',
            'phone_normalized' => '+9665007'.self::uniqueDigits(5),
            'status' => 'new',
        ], $attributes)));
    }

    public function test_source_to_campaign_to_ad_to_sale_agree_and_open_the_lists_they_count_and_another_workspace_is_not_in_it(): void
    {
        $t = $this->provisionTenant('Journey Co');
        [$campaign, $ad, $price] = $this->asTenant($t['tenant'], function () {
            $c = Campaign::create(['platform' => 'snapchat', 'external_id' => 'j1', 'name' => 'حملة الرحلة', 'origin' => Campaign::ORIGIN_SYNC]);
            $s = AdSet::create(['campaign_id' => $c->id, 'external_id' => 'js1', 'name' => 'مجموعة']);

            return [$c, Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'external_id' => 'ja1', 'name' => 'إعلان الرحلة']), LostReason::create(['key' => 'price', 'label' => 'السعر'])];
        });
        $chain = ['campaign_ref_id' => $campaign->id, 'ad_ref_id' => $ad->id];

        // Two spellings of one platform: five leads, one qualified, one won (5,000), one lost for price.
        $this->lead($t, $chain + ['platform' => 'snap']);
        $this->lead($t, $chain + ['platform' => 'snapchat']);
        $this->lead($t, $chain + ['platform' => 'snap', 'status' => 'qualified']);
        $this->lead($t, $chain + ['platform' => 'snapchat', 'status' => 'won', 'won_at' => now(), 'deal_value_minor' => 500000]);
        $this->lead($t, $chain + ['platform' => 'snap', 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $price->id]);

        // Another workspace with the same platform, campaign name and a won lead.
        $other = $this->provisionTenant('Else Journey Co');
        $this->asTenant($other['tenant'], fn () => Campaign::create(['platform' => 'snapchat', 'external_id' => 'j1', 'name' => 'حملة الرحلة', 'origin' => Campaign::ORIGIN_SYNC]));
        $this->lead($other, ['platform' => 'snapchat', 'status' => 'won', 'won_at' => now(), 'deal_value_minor' => 900000]);

        $as = fn (string $url) => $this->actingAs($t['admin'])->getJson($url)->assertOk()->json('data');

        $source = collect($as('/api/v1/reports/marketing-sales')['source_attribution']['rows'])->first(fn ($r) => $r['family'] === 'snapchat');
        $camp = collect($as('/api/v1/campaigns?platform=snapchat')['campaigns'])->firstWhere('id', $campaign->uuid);
        $content = collect($as('/api/v1/creatives?platform=snapchat')['creatives'])->firstWhere('id', $ad->uuid);

        // One chain, one rule: the source, its campaign and its ad say the same about the same five leads.
        foreach ([$source, $camp, $content] as $step) {
            $this->assertSame(5, $step['leads']);
            $this->assertSame(1, $step['won']);
            $this->assertSame(1, $step['lost']);
            $this->assertSame([['price', 1]], collect($step['lost_reasons'])->map(fn ($r) => [$r['key'], $r['count']])->all());
        }
        $this->assertSame($camp['qualified'], $content['qualified']);
        $this->assertSame($camp['qualified'], $source['qualified']);
        $this->assertEquals(5000, $camp['revenue']);
        $this->assertEquals(5000, $content['revenue']);
        $this->assertEquals(5000, $source['revenue']);
        // No spend was recorded, so no cost exists to show: absent, never zero.
        $this->assertNull($camp['cost_per_opportunity'] ?? null);

        // The number opens exactly its list: every spelling the source counted.
        $list = $this->actingAs($t['admin'])->getJson('/api/v1/leads?'.collect($source['values'])->map(fn ($v) => 'platform[]='.$v)->implode('&'))->assertOk();
        $this->assertSame(5, $list->json('meta.total'));
    }
}
