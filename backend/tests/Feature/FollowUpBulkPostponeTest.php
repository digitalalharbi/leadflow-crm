<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\FollowUp;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The way out of a backlog of late calls: put a chosen page of them off together, with one reason. */
class FollowUpBulkPostponeTest extends TestCase
{
    use RefreshDatabase;

    private function lateCall(array $t, ?int $owner = null): string
    {
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => 'متأخر', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'assigned_to' => $owner ?? $t['admin']->id,
        ]));
        $uuid = $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups', ['lead_id' => $lead->uuid, 'due_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data.follow_up.id');
        DB::table('follow_ups')->where('uuid', $uuid)->update(['due_at' => now()->subDays(40), 'assigned_to' => $owner ?? $t['admin']->id]);

        return $uuid;
    }

    public function test_a_page_of_late_calls_moves_together_with_one_reason_and_leaves_a_trace_on_each_lead(): void
    {
        $t = $this->provisionTenant('Backlog Co');
        $ids = [$this->lateCall($t), $this->lateCall($t), $this->lateCall($t)];
        $to = now()->addDays(3)->startOfHour();

        $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => $ids, 'due_at' => $to->toIso8601String(), 'reason' => 'no_answer'])
            ->assertOk()->assertJsonPath('data.moved', 3)->assertJsonPath('data.skipped', 0);

        foreach ($ids as $id) {
            $this->assertSame($to->timestamp, \Illuminate\Support\Carbon::parse(DB::table('follow_ups')->where('uuid', $id)->value('due_at'))->timestamp);
        }
        $this->assertSame(3, DB::table('lead_activities')->where('type', 'note_added')->where('meta->bulk', true)->count());
        $this->actingAs($t['admin'])->getJson('/api/v1/follow-ups/counts')->assertOk()->assertJsonPath('data.overdue', 0);
    }

    public function test_it_needs_a_reason_a_future_time_and_at_most_a_page(): void
    {
        $t = $this->provisionTenant('Backlog Co');
        $id = $this->lateCall($t);
        $future = now()->addDay()->toIso8601String();

        $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => [$id], 'due_at' => $future])->assertUnprocessable();
        $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => [$id], 'due_at' => now()->subDay()->toIso8601String(), 'reason' => 'busy'])->assertUnprocessable();
        $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => array_fill(0, 101, $id), 'due_at' => $future, 'reason' => 'busy'])->assertUnprocessable();
        $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => [$id], 'due_at' => $future, 'reason' => 'because'])->assertUnprocessable();
    }

    public function test_a_rep_moves_only_their_own_and_another_workspaces_calls_are_not_found(): void
    {
        $a = $this->provisionTenant('Backlog A');
        $b = $this->provisionTenant('Backlog B');
        $rep = $this->asTenant($a['tenant'], fn () => $this->makeUser($a['tenant'], Role::Sales));
        $mine = $this->lateCall($a, $rep->id);
        $colleagues = $this->lateCall($a);
        $foreign = $this->lateCall($b);
        $to = now()->addDays(2)->toIso8601String();

        $this->actingAs($rep)->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => [$mine, $colleagues, $foreign], 'due_at' => $to, 'reason' => 'busy'])
            ->assertOk()->assertJsonPath('data.moved', 1)->assertJsonPath('data.skipped', 2);

        $this->assertTrue(\Illuminate\Support\Carbon::parse(DB::table('follow_ups')->where('uuid', $mine)->value('due_at'))->isFuture());
        $this->assertTrue(\Illuminate\Support\Carbon::parse(DB::table('follow_ups')->where('uuid', $colleagues)->value('due_at'))->isPast());
        $this->assertTrue(\Illuminate\Support\Carbon::parse(DB::table('follow_ups')->where('uuid', $foreign)->value('due_at'))->isPast());

        // The other workspace's own admin cannot move A's either.
        $this->actingAs($b['admin'])->postJson('/api/v1/follow-ups/bulk-postpone', ['ids' => [$colleagues], 'due_at' => $to, 'reason' => 'busy'])->assertOk()->assertJsonPath('data.moved', 0);
        $this->assertTrue(\Illuminate\Support\Carbon::parse(DB::table('follow_ups')->where('uuid', $colleagues)->value('due_at'))->isPast());
    }
}
