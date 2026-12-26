<?php

namespace Tests\Feature;

use App\Domain\Campaigns\CampaignMetrics;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\LostReason;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Why each campaign's leads were lost, from the reason the rep chose, in the same period as the campaign's funnel.
 * Isolation: another workspace's lost lead and its reason never reach the first workspace's campaign rows.
 */
class CampaignLossReasonsTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $tenant, array $attributes): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل',
            'phone_normalized' => '+9665005'.self::uniqueDigits(5),
            'status' => 'new',
        ], $attributes)));
    }

    public function test_each_campaign_names_why_its_leads_were_lost_and_another_workspace_is_not_in_it(): void
    {
        $t = $this->provisionTenant('Camp Loss Co');
        [$a, $b, $price, $far] = $this->asTenant($t['tenant'], fn () => [
            Campaign::create(['platform' => 'meta', 'name' => 'A', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']),
            Campaign::create(['platform' => 'tiktok', 'name' => 'B', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']),
            LostReason::create(['key' => 'price', 'label' => 'السعر']),
            LostReason::create(['key' => 'far', 'label' => 'بعيد']),
        ]);

        foreach ([$price, $price, $far] as $reason) {
            $this->lead($t, ['campaign_ref_id' => $a->id, 'status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $reason->id]);
        }
        $this->lead($t, ['campaign_ref_id' => $a->id, 'status' => 'new']);
        $this->lead($t, ['campaign_ref_id' => $b->id, 'status' => 'lost', 'lost_at' => now()]);

        $other = $this->provisionTenant('Else Camp Co');
        $theirs = $this->asTenant($other['tenant'], fn () => LostReason::create(['key' => 'secret', 'label' => 'سر']));
        $this->lead($other, ['status' => 'lost', 'lost_at' => now(), 'lost_reason_id' => $theirs->id]);

        $rows = collect($this->asTenant($t['tenant'], fn () => (new CampaignMetrics($t['admin'], CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()))->rows()))->keyBy('name');

        $this->assertSame(3, $rows['A']['lost']);
        $this->assertSame([['price', 2], ['far', 1]], collect($rows['A']['lost_reasons'])->map(fn ($r) => [$r['key'], $r['count']])->all());
        $this->assertSame(1, $rows['B']['lost']);
        $this->assertSame('unspecified', $rows['B']['lost_reasons'][0]['key']);
        $this->assertNotContains('secret', $rows->flatMap(fn ($r) => collect($r['lost_reasons'])->pluck('key'))->all());
    }
}
