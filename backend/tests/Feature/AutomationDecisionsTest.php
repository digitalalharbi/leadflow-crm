<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionLog;
use App\Enums\Role;
use App\Models\AutomationActionLog;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A recommendation waits for a person; a failed step can be tried again; neither runs twice or across workspaces. */
class AutomationDecisionsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Decide Co');
        $this->lead = $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'سالم', 'phone_normalized' => '+966500000002', 'status' => 'new', 'assigned_to' => $this->t['admin']->id,
        ]));
    }

    private function entry(string $result, string $mode = 'recommend', ?array $action = null): AutomationActionLog
    {
        return $this->asTenant($this->t['tenant'], fn () => app(ActionLog::class)->record(
            $this->lead, null, 'lead.created', $action ?? ['type' => 'add_tag', 'tag' => 'vip'], $result, [], $mode,
        ));
    }

    private function decide(AutomationActionLog $log, string $decision, $as = null)
    {
        return $this->actingAs($as ?? $this->t['admin'])->postJson("/api/v1/automation/history/{$log->uuid}/{$decision}");
    }

    private function tags(): array
    {
        return (array) Lead::withoutGlobalScopes()->findOrFail($this->lead->id)->tags;
    }

    public function test_approving_a_recommendation_does_it_once(): void
    {
        $log = $this->entry(AutomationActionLog::NEEDS_HUMAN);

        $this->actingAs($this->t['admin'])->getJson('/api/v1/automation/history')->assertOk()->assertJsonPath('data.entries.0.can_approve', true);
        $this->assertNotContains('vip', $this->tags(), 'nothing happens before the approval');

        $this->decide($log, 'approve')->assertOk()->assertJsonPath('data.result', 'completed');
        $this->assertContains('vip', $this->tags());
        $this->decide($log, 'approve')->assertStatus(422);
    }

    public function test_ignoring_it_leaves_the_lead_alone(): void
    {
        $log = $this->entry(AutomationActionLog::NEEDS_HUMAN);

        $this->decide($log, 'ignore')->assertOk()->assertJsonPath('data.result', 'skipped');
        $this->decide($log, 'approve')->assertStatus(422);
        $this->assertNotContains('vip', $this->tags());
    }

    public function test_a_failed_step_can_be_tried_again_and_a_hand_off_cannot_be_approved(): void
    {
        $failed = $this->entry(AutomationActionLog::FAILED, 'auto');
        $this->decide($failed, 'retry')->assertOk()->assertJsonPath('data.result', 'completed');
        $this->assertContains('vip', $this->tags());

        $handOff = $this->entry(AutomationActionLog::NEEDS_HUMAN, 'auto', ['type' => 'hand_off']);
        $this->decide($handOff, 'approve')->assertStatus(422);
    }

    public function test_another_workspace_and_a_rep_cannot_decide(): void
    {
        $log = $this->entry(AutomationActionLog::NEEDS_HUMAN);

        $this->decide($log, 'approve', $this->provisionTenant('Other Co')['admin'])->assertNotFound();
        $this->decide($log, 'approve', $this->makeUser($this->t['tenant'], Role::Sales))->assertForbidden();
        $this->assertNotContains('vip', $this->tags());
    }

    public function test_a_routine_can_be_switched_off(): void
    {
        $routine = $this->actingAs($this->t['admin'])->getJson('/api/v1/automation/routines')->assertOk()->json('data.routines');
        $key = collect($routine)->firstWhere('kind', 'agent')['key'];

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/automation/routines/{$key}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    }

    public function test_a_waiting_recommendation_is_on_the_home_screen_until_decided(): void
    {
        $log = $this->entry(AutomationActionLog::NEEDS_HUMAN);
        $waiting = fn () => collect($this->actingAs($this->t['admin'])->getJson('/api/v1/dashboard/command')->assertOk()->json('data.attention'))->firstWhere('key', 'automation_decisions');

        $this->assertSame(1, $waiting()['count']);
        $this->decide($log, 'ignore')->assertOk();
        $this->assertNull($waiting());
    }
}
