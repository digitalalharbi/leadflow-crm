<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The "reached" ring of the work screen is measured on live leads: imported history is neither open-and-reached nor counted, and another workspace changes nothing. */
class WorkSummaryLiveBaseTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $attrs = []): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $attrs) {
            $history = $attrs['history_imported_at'] ?? null;
            unset($attrs['history_imported_at']);
            $lead = Lead::create($attrs + ['full_name' => 'ع', 'phone_normalized' => '+9665065'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta', 'assigned_to' => $t['admin']->id]);
            if ($history) {
                Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['history_imported_at' => $history]);
            }
        });
    }

    public function test_open_live_leaves_imported_history_out_and_ignores_another_workspace(): void
    {
        $a = $this->provisionTenant('Live A');
        $b = $this->provisionTenant('Live B');
        $this->lead($a);
        $this->lead($a, ['first_contact_at' => now()]);
        $this->lead($a, ['history_imported_at' => now()]);
        foreach (range(1, 4) as $_) {
            $this->lead($b);
        }

        $s = $this->actingAs($a['admin'])->getJson('/api/v1/work/summary')->assertOk()->json('data');

        $this->assertSame(3, $s['open']);
        $this->assertSame(2, $s['open_live']);
        $this->assertSame(1, $s['uncontacted']);
        $this->assertSame(1, $s['open_live'] - $s['uncontacted'], 'reached = live open minus uncontacted');
    }
}
