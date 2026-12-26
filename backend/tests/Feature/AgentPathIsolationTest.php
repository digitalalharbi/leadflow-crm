<?php

namespace Tests\Feature;

use App\Domain\Agents\AgentDirectory;
use App\Domain\Agents\Orchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One named isolation proof per agent and automation path: workspace B cannot read, step or decide anything of A's.
 *
 * Paths that already carry their own proof are pinned by name below (a renamed or deleted test fails here, so the map
 * cannot rot); the two that had none, conversations and run threads/reports, are proved in this file.
 */
class AgentPathIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** path => [test class, test method] */
    private const PROVED_ELSEWHERE = [
        'custom agents (list, change, pause, run, delete)' => [CustomAgentsTest::class, 'test_another_company_cannot_see_change_pause_run_or_delete_an_agent'],
        'agent run log and its proposals' => [AgentRunLogDecisionsAndRetriesTest::class, 'test_another_company_never_sees_or_decides_a_run_s_proposals'],
        'automation history: approve, ignore, retry' => [AutomationDecisionsTest::class, 'test_another_workspace_and_a_rep_cannot_decide'],
        'automation journey sends and numbers' => [AutomationJourneyEndToEndTest::class, 'test_another_workspace_neither_sends_nor_sees_these_numbers'],
        'briefings: lost risk, today, conversion, journey' => [AgentBriefingsTest::class, 'test_workspace_b_reads_its_own_findings_only'],
        'agent memory' => [AgentMemoryTest::class, 'test_notes_are_ones_own_and_secrets_are_refused'],
        'routine explanations' => [RoutineExplanationTest::class, 'test_the_other_workspaces_run_counts_only_its_own_and_cannot_read_this_thread'],
    ];

    public function test_every_path_listed_as_proved_elsewhere_still_has_its_test(): void
    {
        foreach (self::PROVED_ELSEWHERE as $path => [$class, $method]) {
            $this->assertTrue(class_exists($class) && method_exists($class, $method), "the isolation proof for '{$path}' is gone: {$class}::{$method}");
        }
    }

    public function test_a_conversation_is_its_askers_workspace_only(): void
    {
        $a = $this->provisionTenant('Conv Iso A');
        $b = $this->provisionTenant('Conv Iso B');

        $thread = $this->actingAs($a['admin'])->postJson('/api/v1/agents/conversations', ['message' => 'كيف الأداء هذا الشهر؟'])->assertCreated()->json('data.thread');

        $this->actingAs($b['admin'])->getJson("/api/v1/agents/threads/{$thread['id']}")->assertNotFound();
        $this->actingAs($b['admin'])->postJson("/api/v1/agents/conversations/{$thread['id']}/messages", ['message' => 'تابع'])->assertNotFound();
        $ids = collect($this->actingAs($b['admin'])->getJson('/api/v1/agents/conversations')->assertOk()->json('data.threads'))->pluck('id');
        $this->assertNotContains($thread['id'], $ids->all());
    }

    public function test_a_routine_run_and_its_report_stay_in_the_workspace_that_ran_it(): void
    {
        $a = $this->provisionTenant('Run Iso A');
        $b = $this->provisionTenant('Run Iso B');

        $thread = $this->actingAs($a['admin'])->postJson('/api/v1/agents/routines/weekly_report/run')->assertOk()->json('data.thread');
        $report = $this->actingAs($a['admin'])->getJson('/api/v1/agent-reports')->assertOk()->json('data.reports');
        $this->assertCount(1, $report);

        $this->actingAs($b['admin'])->getJson("/api/v1/agents/threads/{$thread['id']}")->assertNotFound();
        $this->actingAs($b['admin'])->getJson('/api/v1/agent-reports')->assertOk()->assertJsonCount(0, 'data.reports');
        $this->actingAs($b['admin'])->getJson("/api/v1/agent-reports/{$report[0]['id']}")->assertNotFound();
    }

    public function test_the_routine_switch_of_one_workspace_does_not_move_anothers(): void
    {
        $a = $this->provisionTenant('Switch Iso A');
        $b = $this->provisionTenant('Switch Iso B');
        $key = array_key_first(AgentDirectory::ROUTINES);

        $state = fn (array $t) => collect($this->actingAs($t['admin'])->getJson('/api/v1/automation/routines')->assertOk()->json('data.routines'))->firstWhere('key', $key);
        $state($a);
        $state($b);
        $this->actingAs($a['admin'])->patchJson("/api/v1/automation/routines/{$key}", ['is_active' => false])->assertOk();
        $this->assertFalse((bool) ($state($a)['is_active'] ?? $state($a)['active'] ?? true));
        $this->assertTrue((bool) ($state($b)['is_active'] ?? $state($b)['active'] ?? false), "A's switch is not B's");
        $this->assertNotNull(app(Orchestrator::class));
    }
}
