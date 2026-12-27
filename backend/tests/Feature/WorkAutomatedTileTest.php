<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The «automated» tile on Work now opens a list, and the number is that list's length, per workspace. */
class WorkAutomatedTileTest extends TestCase
{
    use RefreshDatabase;

    private function nurturing(array $t, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->asTenant($t['tenant'], function () use ($t, $i) {
                $lead = Lead::create([
                    'full_name' => 'آلي '.$i,
                    'phone_normalized' => '+9665'.random_int(10000000, 99999999),
                    'assigned_to' => $t['admin']->id,
                ]);
                $lead->forceFill(['automation_state' => Lead::AUTOMATION_NURTURING])->saveQuietly();
            });
        }
    }

    public function test_the_tile_number_equals_the_list_it_opens_and_another_workspace_adds_nothing(): void
    {
        $a = $this->provisionTenant('Auto A');
        $b = $this->provisionTenant('Auto B');
        $this->nurturing($a, 3);
        $this->nurturing($b, 5);

        $this->actingAs($a['admin']);
        $n = $this->getJson('/api/v1/work/summary')->assertOk()->json('data.automated');
        $list = $this->getJson('/api/v1/leads?view=automated&per_page=100')->assertOk()->json('data');

        $this->assertSame(3, $n);
        $this->assertCount($n, $list);
    }

    public function test_remaining_equals_the_queue_list_it_opens_not_the_ranked_window(): void
    {
        $a = $this->provisionTenant('Queue A');
        $b = $this->provisionTenant('Queue B');
        $this->nurturing($a, 2);   // left to the journey: not in the queue
        $this->nurturing($b, 4);
        foreach ([$a, $b] as $i => $t) {
            for ($k = 0; $k < ($i === 0 ? 55 : 7); $k++) {   // more than the 50-lead ranking window in A
                $this->asTenant($t['tenant'], fn () => Lead::create([
                    'full_name' => 'عميل '.$k,
                    'phone_normalized' => '+9665'.self::uniqueDigits(8),
                    'assigned_to' => $t['admin']->id,
                ]));
            }
        }

        $this->actingAs($a['admin']);
        $remaining = $this->getJson('/api/v1/work/next')->assertOk()->json('data.remaining');
        $list = $this->getJson('/api/v1/leads?view=queue&per_page=100')->assertOk()->json('data');

        $this->assertSame(55, $remaining);
        $this->assertCount($remaining, $list);
    }
}
