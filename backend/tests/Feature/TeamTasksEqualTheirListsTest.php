<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The manager's team tasks: each person's overdue and upcoming number in the load strip equals the length of the list the
 * board opens for that person (`/tasks/board?assignee=<id>&expand[]=<lane>`), follow-ups and tasks together, and the
 * strip's rows add up to the whole board. A second workspace with its own team changes none of it, and a rep gets no strip.
 * Fixed dates far in the past and the future (the "today" lane moves with the clock and is left out): no clock arithmetic.
 */
class TeamTasksEqualTheirListsTest extends TestCase
{
    use RefreshDatabase;

    private const PAST = '2026-01-05 10:00:00';

    private const FUTURE = '2031-01-05 10:00:00';

    private function work(array $t, $user, int $lateFollowUps, int $lateTasks, int $laterFollowUps, int $laterTasks, int $someday): void
    {
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $user->id]));
        $follow = fn ($due) => $this->asTenant($t['tenant'], fn () => FollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $user->id, 'created_by' => $user->id, 'due_at' => $due]));
        $task = fn ($due) => $this->asTenant($t['tenant'], fn () => Task::create(['title' => 'مهمة', 'assigned_to' => $user->id, 'created_by' => $user->id, 'due_at' => $due, 'status' => 'open', 'priority' => 'normal']));

        foreach (range(1, $lateFollowUps) as $_) {
            $follow(self::PAST);
        }
        foreach (range(1, $lateTasks) as $_) {
            $task(self::PAST);
        }
        foreach (range(1, $laterFollowUps) as $_) {
            $follow(self::FUTURE);
        }
        foreach (range(1, $laterTasks) as $_) {
            $task(self::FUTURE);
        }
        foreach (range(1, $someday) as $_) {
            $task(null);
        }
    }

    public function test_each_persons_number_equals_the_list_and_another_workspace_changes_nothing(): void
    {
        $a = $this->provisionTenant('Tasks A');
        $b = $this->provisionTenant('Tasks B');
        $one = $this->makeUser($a['tenant']);
        $two = $this->makeUser($a['tenant']);
        $this->work($a, $one, 2, 3, 1, 2, 1);
        $this->work($a, $two, 1, 1, 3, 0, 2);
        $this->work($b, $this->makeUser($b['tenant']), 4, 4, 4, 4, 4);

        $this->actingAs($a['admin']);
        $board = $this->getJson('/api/v1/tasks/board')->assertOk()->json('data');
        $this->assertCount(2, $board['load']);

        foreach ($board['load'] as $row) {
            foreach (['overdue', 'upcoming'] as $lane) {
                $mine = $this->getJson("/api/v1/tasks/board?assignee={$row['id']}&expand[]={$lane}")->assertOk()->json('data');
                $listed = count(array_filter($mine['items'], fn ($i) => $i['bucket'] === $lane));

                $this->assertSame($row[$lane], $listed, "{$row['name']} {$lane}");
                $this->assertSame($row[$lane], $mine['counts'][$lane], "{$row['name']} {$lane} count");
                $this->assertFalse($mine['more'][$lane]);
            }
        }

        foreach (['overdue', 'upcoming'] as $lane) {
            $this->assertSame($board['counts'][$lane], array_sum(array_column($board['load'], $lane)), "strip adds up to the board: {$lane}");
        }
    }

    public function test_a_rep_has_no_strip_and_sees_only_their_own_numbers(): void
    {
        $a = $this->provisionTenant('Tasks C');
        $rep = $this->makeUser($a['tenant']);
        $other = $this->makeUser($a['tenant']);
        $this->work($a, $rep, 1, 2, 0, 1, 0);
        $this->work($a, $other, 5, 5, 5, 5, 5);

        $body = $this->actingAs($rep)->getJson('/api/v1/tasks/board')->assertOk()->json('data');

        $this->assertNull($body['load']);
        $this->assertSame(3, $body['counts']['overdue']);
        $this->assertSame(3, count(array_filter($body['items'], fn ($i) => $i['bucket'] === 'overdue')));
    }
}
