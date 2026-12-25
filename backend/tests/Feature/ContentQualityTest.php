<?php

namespace Tests\Feature;

use App\Domain\Campaigns\CreativePerformance;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lead quality per content item: "qualified" is the funnel's own rule, revenue is only what won leads were worth,
 * and the reasons for the lost ones are the rep's. Isolation: another workspace's ad and reasons never appear.
 */
class ContentQualityTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $tenant, array $attributes): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل',
            'phone_normalized' => '+9665006'.self::uniqueDigits(5),
            'status' => 'new',
        ], $attributes)));
    }

    public function test_each_ad_has_funnel_qualified_won_revenue_and_loss_reasons_and_another_workspace_is_not_in_it(): void
    {
        $t = $this->provisionTenant('Content Co');
        [$ad, $price] = $this->asTenant($t['tenant'], function () {
            $c = Campaign::create(['platform' => 'snapchat', 'external_id' => 'c1', 'name' => 'ح', 'origin' => Campaign::ORIGIN_SYNC]);
            $s = AdSet::create(['campaign_id' => $c->id, 'external_id' => 's1', 'name' => 'م']);

            return [Ad::create(['campaign_id' => $c->id, 'ad_set_id' => $s->id, 'external_id' => 'a1', 'name' => 'إعلان']), LostReason::create(['key' => 'price', 'label' => 'السعر'])];
        });

        $this->lead($t, ['ad_ref_id' => $ad->id]);
        $this->lead($t, ['ad_ref_id' => $ad->id, 'status' => 'qualified']);
        $this->lead($t, ['ad_ref_id' => $ad->id, 'status' => 'won', 'won_at' => now(), 'deal_value_minor' => 500000]);
        $this->lead($t, ['ad_ref_id' => $ad->id, 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $price->id, 'deal_value_minor' => 900000]);

        $other = $this->provisionTenant('Else Content Co');
        $theirs = $this->asTenant($other['tenant'], fn () => LostReason::create(['key' => 'secret', 'label' => 'سر']));
        $this->lead($other, ['status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $theirs->id]);

        $rows = $this->asTenant($t['tenant'], fn () => app(CreativePerformance::class)->rows(30));

        $this->assertCount(1, $rows);
        $this->assertSame(4, $rows[0]['leads']);
        $this->assertSame(2, $rows[0]['qualified']);
        $this->assertSame(1, $rows[0]['won']);
        $this->assertSame(5000.0, $rows[0]['revenue']);
        $this->assertSame(1, $rows[0]['lost']);
        $this->assertSame([['price', 1]], collect($rows[0]['lost_reasons'])->map(fn ($r) => [$r['key'], $r['count']])->all());
    }
}
