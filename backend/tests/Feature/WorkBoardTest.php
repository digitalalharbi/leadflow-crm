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
}
