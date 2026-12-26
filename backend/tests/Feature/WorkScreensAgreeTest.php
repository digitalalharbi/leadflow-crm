<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «يومي», the follow-ups tabs, the tasks board and the leads list count the same late calls: the number on each strip is
 * the length of the list it opens, for the same person, and another workspace's late calls change none of them.
 */
class WorkScreensAgreeTest extends TestCase
{
    use RefreshDatabase;

    private function lateCall(array $t, string $status): void
    {
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'assigned_to' => $t['admin']->id]));
        $uuid = $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups', ['lead_id' => $lead->uuid, 'due_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data.follow_up.id');
        DB::table('follow_ups')->where('uuid', $uuid)->update(['due_at' => now()->subDays(3), 'assigned_to' => $t['admin']->id]);
        DB::table('leads')->where('id', $lead->id)->update(['status' => $status, 'first_contact_at' => now()->subDays(5), 'next_follow_up_at' => now()->subDays(3)]);
    }

    public function test_each_strip_number_equals_the_list_it_opens_and_another_workspace_changes_nothing(): void
    {
        $a = $this->provisionTenant('Agree A');
        $b = $this->provisionTenant('Agree B');
        foreach (['contacted', 'contacted', 'lost'] as $status) {
            $this->lateCall($a, $status);
        }
        $this->lateCall($b, 'contacted');
        $this->lateCall($b, 'contacted');

        $this->actingAs($a['admin']);
        $followUps = $this->getJson('/api/v1/follow-ups/counts')->assertOk()->json('data.overdue');
        $list = $this->getJson('/api/v1/follow-ups?bucket=overdue&per_page=100')->assertOk()->json('data');
        $board = $this->getJson('/api/v1/tasks/board')->assertOk()->json('data.counts.overdue');
        $day = $this->getJson('/api/v1/my-day')->assertOk();
        $leads = $this->getJson('/api/v1/leads?overdue=1&per_page=100')->assertOk()->json('data');

        $this->assertSame(2, $followUps);
        $this->assertCount($followUps, $list);
        $this->assertSame($followUps, $board);
        $this->assertSame($followUps, $day->json('data.counts.overdue'));
        $this->assertCount($followUps, $leads);
        $this->assertCount($followUps, collect($day->json('data.items'))->filter(fn ($i) => in_array('overdue', $i['kinds'], true)));
    }
}
