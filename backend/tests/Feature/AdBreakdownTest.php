<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\LostReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Why an ad's leads were lost and how their last call ended: a split of the leads the row already counts, isolated per workspace. */
class AdBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private function seedAd(array $t, string $ext): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $ext) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => $ext, 'name' => 'حملة '.$ext, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);
            $price = LostReason::create(['key' => 'price', 'label' => 'السعر', 'sort_order' => 1, 'is_active' => true]);
            $mk = fn (string $status, ?int $reason = null) => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665064'.self::uniqueDigits(5), 'status' => $status, 'lost_reason_id' => $reason, 'platform' => 'meta', 'campaign_id' => $ext, 'campaign_ref_id' => $c->id, 'assigned_to' => $t['admin']->id]);
            $a = $mk('lost', $price->id);
            $mk('lost', $price->id);
            $mk('lost');
            $b = $mk('new');
            // Two calls on one lead: only the latest outcome counts.
            Call::create(['lead_id' => $a->id, 'user_id' => $t['admin']->id, 'provider' => 'manual', 'direction' => 'outbound', 'status' => 'completed', 'outcome' => 'no_answer', 'started_at' => now()->subHour()]);
            Call::create(['lead_id' => $a->id, 'user_id' => $t['admin']->id, 'provider' => 'manual', 'direction' => 'outbound', 'status' => 'completed', 'outcome' => 'not_interested', 'started_at' => now()]);
            Call::create(['lead_id' => $b->id, 'user_id' => $t['admin']->id, 'provider' => 'manual', 'direction' => 'outbound', 'status' => 'initiated', 'started_at' => now()]);
        });
    }

    private function row(array $t, string $ext): ?array
    {
        $rows = $this->actingAs($t['admin'])->getJson('/api/v1/ad-kpis?breakdown=1&level=campaign&from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString())->assertOk()->json('data.rows');

        return collect($rows)->firstWhere('external_id', $ext);
    }

    public function test_reasons_add_up_to_lost_and_only_the_last_call_outcome_counts(): void
    {
        $a = $this->provisionTenant('Breakdown A');
        $this->seedAd($a, 'ad1');
        $row = $this->row($a, 'ad1');

        $this->assertSame(3, $row['kpis']['lost']['value']);
        $reasons = collect($row['breakdown']['lost_reasons']);
        $this->assertSame($row['kpis']['lost']['value'], $reasons->sum('count'));
        $this->assertSame(2, $reasons->firstWhere('key', 'price')['count']);
        $this->assertSame(1, $reasons->firstWhere('key', 'unspecified')['count']);
        $this->assertSame([['outcome' => 'not_interested', 'count' => 1]], $row['breakdown']['last_outcomes']);
    }

    public function test_another_workspace_sees_none_of_it_and_without_the_flag_there_is_no_breakdown(): void
    {
        $a = $this->provisionTenant('Breakdown A');
        $b = $this->provisionTenant('Breakdown B');
        $this->seedAd($a, 'shared');
        $this->seedAd($b, 'shared');
        $b2 = $this->row($b, 'shared');
        $this->assertSame(3, $b2['kpis']['leads']['value'] + 0 === 4 ? 3 : 0);
        $this->assertSame(3, collect($b2['breakdown']['lost_reasons'])->sum('count'));
        $this->assertCount(1, $b2['breakdown']['last_outcomes']);

        $plain = $this->actingAs($a['admin'])->getJson('/api/v1/ad-kpis?level=campaign&from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString())->assertOk()->json('data.rows.0');
        $this->assertArrayNotHasKey('breakdown', $plain);
    }
}
