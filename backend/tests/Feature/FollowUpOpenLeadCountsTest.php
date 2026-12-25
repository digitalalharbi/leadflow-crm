<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A pending call on a lead that was won or lost is not owed to anyone, so it is in no "late" number: the follow-ups
 * tabs, the tasks board and their counts all agree with the open-lead rule Today and the leads list use.
 */
class FollowUpOpenLeadCountsTest extends TestCase
{
    use RefreshDatabase;

    private function lateCall(array $t, string $status): string
    {
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'assigned_to' => $t['admin']->id]));
        $uuid = $this->actingAs($t['admin'])->postJson('/api/v1/follow-ups', ['lead_id' => $lead->uuid, 'due_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data.follow_up.id');
        DB::table('follow_ups')->where('uuid', $uuid)->update(['due_at' => now()->subDays(30), 'assigned_to' => $t['admin']->id]);
        // Closed by a path that leaves the step pending, as older data does. Every status past "new" carries the
        // contact time the leads_contacted_requires_contact_time constraint demands; the constraint stays as it is.
        DB::table('leads')->where('id', $lead->id)->update(['status' => $status, 'first_contact_at' => now()->subDays(40)]);

        return $uuid;
    }

    public function test_a_late_call_on_a_closed_lead_is_in_no_late_number_and_the_count_equals_the_list(): void
    {
        $t = $this->provisionTenant('Open Rule Co');
        $open = $this->lateCall($t, 'contacted');
        $this->lateCall($t, 'lost');
        $this->lateCall($t, 'won');
        $this->lateCall($t, 'invalid');

        $counts = $this->actingAs($t['admin'])->getJson('/api/v1/follow-ups/counts')->assertOk()->json('data.overdue');
        $list = $this->actingAs($t['admin'])->getJson('/api/v1/follow-ups?bucket=overdue&per_page=100')->assertOk();

        $this->assertSame(1, $counts);
        $this->assertCount($counts, $list->json('data'));
        $this->assertSame($open, $list->json('data.0.id'));

        $board = $this->actingAs($t['admin'])->getJson('/api/v1/tasks/board')->assertOk();
        $this->assertSame($counts, $board->json('data.counts.overdue'));
    }

    public function test_another_workspaces_closed_calls_change_nothing_here(): void
    {
        $a = $this->provisionTenant('Open Rule A');
        $b = $this->provisionTenant('Open Rule B');
        $this->lateCall($a, 'contacted');
        $this->lateCall($b, 'contacted');
        $this->lateCall($b, 'lost');

        $this->actingAs($a['admin'])->getJson('/api/v1/follow-ups/counts')->assertOk()->assertJsonPath('data.overdue', 1);
        $this->actingAs($b['admin'])->getJson('/api/v1/follow-ups/counts')->assertOk()->assertJsonPath('data.overdue', 1);
    }
}
