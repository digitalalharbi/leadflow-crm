<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The dashboard journey's «ينتظر الفريق» is a LeadCounters rule (`team_waiting`), so the number is the length of the
 * list it opens (`/leads?view=team_waiting`), and another workspace's leads are in neither.
 */
class JourneyWaitingOpensItsListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_waiting_step_equals_its_list_and_the_other_workspace_is_not_in_either(): void
    {
        $a = $this->provisionTenant('Waiting A');
        $b = $this->provisionTenant('Waiting B');

        $this->asTenant($a['tenant'], function () {
            foreach (range(1, 4) as $i) {
                Lead::create(['full_name' => 'حار '.$i, 'phone_normalized' => '+96650011000'.$i, 'status' => 'new', 'temperature' => 'hot']);
            }
            Lead::create(['full_name' => 'مكسوب', 'phone_normalized' => '+966500110010', 'status' => 'won']);
            Lead::create(['full_name' => 'عادي', 'phone_normalized' => '+966500110011', 'status' => 'new']);
        });

        $this->asTenant($b['tenant'], function () {
            foreach (range(1, 7) as $i) {
                Lead::create(['full_name' => 'ب '.$i, 'phone_normalized' => '+96650012000'.$i, 'status' => 'new', 'temperature' => 'hot']);
            }
        });

        $steps = collect($this->actingAs($a['admin'])->getJson('/api/v1/dashboard/journey?days=7')->assertOk()->json('data.steps'))->keyBy('key');
        $list = (int) $this->actingAs($a['admin'])->getJson('/api/v1/leads?view=team_waiting&per_page=100')->assertOk()->json('meta.total');

        $this->assertSame(4, $steps['waiting']['count']);
        $this->assertSame($steps['waiting']['count'], $list);
        $this->assertSame(7, (int) $this->actingAs($b['admin'])->getJson('/api/v1/leads?view=team_waiting&per_page=100')->json('meta.total'));
    }
}
