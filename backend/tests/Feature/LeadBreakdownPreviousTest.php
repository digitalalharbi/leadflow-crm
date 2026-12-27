<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A breakdown row can carry what it was in the window just before. The key is absent when no comparison is asked for, null when the
 * earlier window was empty (not a fall to zero), the real count when it was not, and another workspace's leads are in neither window.
 */
class LeadBreakdownPreviousTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $platform, int $daysAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($platform, $daysAgo) {
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665080'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform]);
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($daysAgo)->setTime(12, 0)]);
        });
    }

    public function test_previous_is_the_same_list_one_window_earlier_and_absent_without_a_comparison(): void
    {
        $a = $this->provisionTenant('Prev A');
        $b = $this->provisionTenant('Prev B');
        foreach ([1, 2, 3] as $d) {
            $this->lead($a, 'meta', $d);
        }
        $this->lead($a, 'tiktok', 1);
        foreach ([8, 9] as $d) {
            $this->lead($a, 'meta', $d);
        }
        foreach ([1, 2, 8, 9, 9] as $d) {
            $this->lead($b, 'meta', $d);
        }
        $from = now()->subDays(6)->toDateString();
        $to = now()->toDateString();

        $plain = $this->actingAs($a['admin'])->getJson("/api/v1/analytics/breakdown?dimension=platform&date_from={$from}&date_to={$to}")->assertOk()->json('data');
        $this->assertArrayNotHasKey('previous_total', $plain);
        $this->assertArrayNotHasKey('previous', $plain['rows'][0]);

        $with = $this->actingAs($a['admin'])->getJson("/api/v1/analytics/breakdown?dimension=platform&compare=1&date_from={$from}&date_to={$to}")->assertOk()->json('data');
        $rows = collect($with['rows']);
        $this->assertSame(2, $with['previous_total'], "workspace B's leads are in neither window");
        $this->assertSame(2, $rows->firstWhere('value', 'meta')['previous']);
        $this->assertSame(0, $rows->firstWhere('value', 'tiktok')['previous'], 'a value the earlier window did not have is a real 0');
        $this->assertSame(3, $rows->firstWhere('value', 'meta')['count']);
    }

    public function test_an_empty_earlier_window_is_unknown_not_zero_and_no_range_has_no_before(): void
    {
        $a = $this->provisionTenant('Prev C');
        $this->lead($a, 'meta', 1);
        $from = now()->subDays(6)->toDateString();

        $data = $this->actingAs($a['admin'])->getJson("/api/v1/analytics/breakdown?dimension=platform&compare=1&date_from={$from}")->assertOk()->json('data');
        $this->assertNull($data['previous_total']);
        $this->assertNull($data['rows'][0]['previous']);

        $none = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=platform&compare=1')->assertOk()->json('data');
        $this->assertArrayNotHasKey('previous_total', $none);
    }
}
