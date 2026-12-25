<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The work board: call backs and tasks in one list by urgency. It reuses the follow-ups and tasks scopes, so a rep sees
 * only their own work and a tenant never sees another's.
 */
class WorkBoardTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha');
    }

    private function followUp(array $tenant, $lead, $user, $due): FollowUp
    {
        return $this->asTenant($tenant['tenant'], fn () => FollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $user->id, 'created_by' => $user->id, 'due_at' => $due]));
    }

    private function task(array $tenant, string $title, $user, $due): Task
    {
        return $this->asTenant($tenant['tenant'], fn () => Task::create(['title' => $title, 'assigned_to' => $user->id, 'created_by' => $user->id, 'due_at' => $due, 'status' => 'open', 'priority' => 'normal']));
    }

    public function test_it_groups_follow_ups_and_tasks_by_urgency_and_counts_what_it_lists(): void
    {
        $admin = $this->a['admin'];
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'Sara', 'phone' => '0551112222']));

        $this->followUp($this->a, $lead, $admin, now()->subDay());
        $this->task($this->a, 'Late task', $admin, now()->subHours(2));
        $this->task($this->a, 'Someday', $admin, null);
        $this->task($this->a, 'Next week', $admin, now()->addWeek());

        $body = $this->actingAs($admin)->getJson('/api/v1/tasks/board')->assertOk()->json('data');

        $this->assertSame(['overdue' => 2, 'today' => 0, 'upcoming' => 2], $body['counts']);
        foreach (['overdue', 'today', 'upcoming'] as $bucket) {
            $this->assertSame($body['counts'][$bucket], count(array_filter($body['items'], fn ($i) => $i['bucket'] === $bucket)), $bucket);
            $this->assertFalse($body['more'][$bucket]);
        }
        $this->assertContains('follow_up', array_column($body['items'], 'kind'));
        $this->assertNotNull($body['load']);
    }

    public function test_a_rep_sees_only_their_own_work_and_no_load_strip(): void
    {
        $rep = $this->makeUser($this->a['tenant']);
        $other = $this->makeUser($this->a['tenant']);
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'L', 'phone' => '0553334444', 'assigned_to' => $rep->id]));

        $this->followUp($this->a, $lead, $rep, now()->subHour());
        $this->followUp($this->a, $lead, $other, now()->subHour());
        $this->task($this->a, 'Mine', $rep, now()->subHour());
        $this->task($this->a, 'Theirs', $other, now()->subHour());

        $body = $this->actingAs($rep)->getJson('/api/v1/tasks/board')->assertOk()->json('data');

        $this->assertSame(2, $body['counts']['overdue']);
        $this->assertNull($body['load']);
        foreach ($body['items'] as $item) {
            $this->assertSame($rep->uuid, $item['assignee']['id']);
        }

        // A rep cannot widen the board to a colleague with the filter.
        $filtered = $this->actingAs($rep)->getJson('/api/v1/tasks/board?assignee='.$other->uuid)->json('data');
        $this->assertSame(2, $filtered['counts']['overdue']);
    }

    public function test_a_manager_gets_each_persons_load_and_can_filter_to_one(): void
    {
        $rep = $this->makeUser($this->a['tenant']);
        $this->task($this->a, 'Rep task', $rep, now()->subHour());
        $this->task($this->a, 'Admin task', $this->a['admin'], now()->addWeek());

        $body = $this->actingAs($this->a['admin'])->getJson('/api/v1/tasks/board')->json('data');
        $row = collect($body['load'])->firstWhere('id', $rep->uuid);
        $this->assertSame(['overdue' => 1, 'today' => 0, 'upcoming' => 0], ['overdue' => $row['overdue'], 'today' => $row['today'], 'upcoming' => $row['upcoming']]);

        $one = $this->actingAs($this->a['admin'])->getJson('/api/v1/tasks/board?assignee='.$rep->uuid)->json('data');
        $this->assertSame(['overdue' => 1, 'today' => 0, 'upcoming' => 0], $one['counts']);
    }

    public function test_one_tenant_cannot_see_another_tenants_board_items_or_people(): void
    {
        $b = $this->provisionTenant('Beta');
        $leadB = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'Beta Lead', 'phone' => '0559990000']));
        $this->followUp($b, $leadB, $b['admin'], now()->subHour());
        $this->task($b, 'Beta task', $b['admin'], now()->subHour());

        $body = $this->actingAs($this->a['admin'])->getJson('/api/v1/tasks/board')->assertOk()->json('data');
        $this->assertSame(['overdue' => 0, 'today' => 0, 'upcoming' => 0], $body['counts']);
        $this->assertSame([], $body['items']);
        $this->assertSame([], $body['load']);

        // Filtering by a person of the other tenant finds nobody and shows nothing of theirs.
        $filtered = $this->actingAs($this->a['admin'])->getJson('/api/v1/tasks/board?assignee='.$b['admin']->uuid)->json('data');
        $this->assertSame([], $filtered['items']);
        $this->assertStringNotContainsString('Beta', json_encode($filtered));
    }

    public function test_a_long_lane_is_cut_with_more_and_opens_in_full_with_the_same_count(): void
    {
        $admin = $this->a['admin'];
        foreach (range(1, 45) as $n) {
            $this->task($this->a, "Late $n", $admin, now()->subMinutes($n));
        }

        $cut = $this->actingAs($admin)->getJson('/api/v1/tasks/board')->assertOk()->json('data');
        $this->assertSame(45, $cut['counts']['overdue']);
        $this->assertTrue($cut['more']['overdue']);
        $this->assertCount(40, array_filter($cut['items'], fn ($i) => $i['bucket'] === 'overdue'));

        $full = $this->actingAs($admin)->getJson('/api/v1/tasks/board?expand[]=overdue')->assertOk()->json('data');
        $this->assertFalse($full['more']['overdue']);
        $this->assertCount(45, array_filter($full['items'], fn ($i) => $i['bucket'] === 'overdue'));

        $this->actingAs($admin)->getJson('/api/v1/tasks/board?expand[]=nonsense')->assertStatus(422);
    }

    public function test_a_hot_customers_call_is_ranked_first_even_when_a_colder_one_waited_longer_and_past_the_page_cap(): void
    {
        $admin = $this->a['admin'];
        $cold = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'Cold', 'phone' => '0551110000', 'temperature' => 'cold']));
        $hot = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'Hot', 'phone' => '0551110001', 'temperature' => 'hot']));

        // 45 older calls of a cold customer (more than a lane's page of 40), and one later call of a hot one.
        for ($i = 0; $i < 45; $i++) {
            $this->followUp($this->a, $cold, $admin, now()->subDays(10)->addMinutes($i));
        }
        $this->followUp($this->a, $hot, $admin, now()->subHours(3));

        $body = $this->actingAs($admin)->getJson('/api/v1/tasks/board')->assertOk()->json('data');
        $overdue = array_values(array_filter($body['items'], fn ($i) => $i['bucket'] === 'overdue'));

        $this->assertSame(46, $body['counts']['overdue']);
        $this->assertTrue($body['more']['overdue']);
        $this->assertSame('Hot', $overdue[0]['lead']['name']);
        $this->assertTrue($overdue[0]['hot']);
        $this->assertSame(1, $body['summary']['hot_overdue']);
        $this->assertGreaterThanOrEqual(239, $body['summary']['oldest_overdue_hours']);
    }

    public function test_the_summary_counts_what_was_finished_in_a_week_and_leaves_an_unmeasured_rate_null(): void
    {
        $admin = $this->a['admin'];
        $empty = $this->actingAs($admin)->getJson('/api/v1/tasks/board')->assertOk()->json('data.summary');
        $this->assertNull($empty['on_time_pct']);
        $this->assertNull($empty['oldest_overdue_hours']);
        $this->assertSame(0, $empty['done_7d']);

        $this->asTenant($this->a['tenant'], function () use ($admin) {
            Task::create(['title' => 'In time', 'assigned_to' => $admin->id, 'created_by' => $admin->id, 'due_at' => now()->subHour(), 'status' => 'done', 'priority' => 'normal', 'completed_at' => now()->subHours(2)]);
            Task::create(['title' => 'Late', 'assigned_to' => $admin->id, 'created_by' => $admin->id, 'due_at' => now()->subDay(), 'status' => 'done', 'priority' => 'normal', 'completed_at' => now()->subHours(2)]);
            Task::create(['title' => 'Long ago', 'assigned_to' => $admin->id, 'created_by' => $admin->id, 'due_at' => now()->subDays(30), 'status' => 'done', 'priority' => 'normal', 'completed_at' => now()->subDays(20)]);
        });

        $summary = $this->actingAs($admin)->getJson('/api/v1/tasks/board')->assertOk()->json('data.summary');

        $this->assertSame(2, $summary['done_7d']);
        $this->assertSame(50, $summary['on_time_pct']);
    }

    public function test_another_workspaces_work_never_reaches_the_summary_or_the_ranking(): void
    {
        $b = $this->provisionTenant('Beta');
        $lead = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'Beta Hot', 'phone' => '0552220000', 'temperature' => 'hot']));
        $this->followUp($b, $lead, $b['admin'], now()->subDays(5));

        $body = $this->actingAs($this->a['admin'])->getJson('/api/v1/tasks/board')->assertOk()->json('data');

        $this->assertSame(0, $body['counts']['overdue']);
        $this->assertSame(0, $body['summary']['hot_overdue']);
        $this->assertNull($body['summary']['oldest_overdue_hours']);
        $this->assertSame([], $body['items']);
    }
}
