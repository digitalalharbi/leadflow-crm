<?php

namespace Tests\Feature;

use App\Domain\Agents\Custom\CustomAgentGuardrails;
use App\Enums\Role;
use App\Models\ActionProposal;
use App\Models\Campaign;
use App\Models\CustomAgent;
use App\Models\CustomAgentRun;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Agents a workspace writes: a fixed tool whitelist, a daily cap, pause that holds, and nothing that reaches an ad
 * account. Tenant isolation is proven by test_another_company_cannot_see_change_pause_run_or_delete_an_agent.
 */
class CustomAgentsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Custom Agents Co');
    }

    private function payload(array $with = []): array
    {
        return $with + [
            'name' => 'مراقب الحملات', 'role' => 'راقب الحملات وبلّغني عن أي حملة تصرف بلا عملاء مؤهلين.',
            'tools' => ['analyze_campaigns', 'get_performance'], 'trigger' => 'manual', 'mode' => 'recommend',
        ];
    }

    private function make(array $with = [], ?array $tenant = null): string
    {
        return $this->actingAs(($tenant ?? $this->t)['admin'])->postJson('/api/v1/agents/custom', $this->payload($with))->assertCreated()->json('data.agent.id');
    }

    private function wastefulCampaign(): void
    {
        $this->asTenant($this->t['tenant'], function () {
            Integration::create(['provider' => 'meta', 'name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 'tok'], 'is_active' => true]);
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => 'c1', 'name' => 'حملة تصرف', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]);

            foreach (range(0, 6) as $d) {
                MetricSnapshot::create(['campaign_id' => $campaign->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => now()->subDays($d)->toDateString(), 'spend_minor' => 10000, 'impressions' => 1000, 'clicks' => 20]);
            }

            foreach (range(0, 11) as $i) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+96650000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'status' => 'new']);
                DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $campaign->id]);
            }
        });
    }

    public function test_an_administrator_writes_an_agent_and_the_server_keeps_it_inside_the_whitelist(): void
    {
        $id = $this->make();
        $this->actingAs($this->t['admin'])->getJson('/api/v1/agents/custom')->assertOk()
            ->assertJsonPath('data.agents.0.id', $id)->assertJsonPath('data.agents.0.is_paused', false)
            ->assertJsonPath('data.limits.daily_runs', CustomAgentGuardrails::DAILY_RUNS);

        // A tool that files, saves or writes is not on the list, whatever the screen sent.
        foreach (['propose_action', 'build_weekly_report', 'draft_creative', 'ask_agent', 'rm -rf'] as $tool) {
            $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/custom', $this->payload(['name' => 'x'.$tool, 'tools' => [$tool]]))->assertStatus(422);
        }

        // Automatic with nothing to act on is refused.
        $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/custom', $this->payload(['name' => 'آلي', 'tools' => ['get_performance'], 'mode' => 'auto']))
            ->assertStatus(422)->assertJsonPath('errors.mode.0', 'agents.custom.autoNeedsAnalysis');
        $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/custom', $this->payload(['trigger' => 'schedule']))->assertStatus(422);
        $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/custom', $this->payload(['name' => 'مكرر']))->assertCreated();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/custom', $this->payload(['name' => 'مكرر']))->assertStatus(422)->assertJsonPath('errors.name.0', 'agents.custom.nameTaken');
    }

    public function test_a_workspace_has_at_most_five_agents_and_only_an_administrator_writes_them(): void
    {
        foreach (range(1, CustomAgentGuardrails::MAX_AGENTS) as $i) {
            $this->make(['name' => "وكيل {$i}"]);
        }

        $this->actingAs($this->t['admin'])->postJson('/api/v1/agents/custom', $this->payload(['name' => 'السادس']))
            ->assertStatus(422)->assertJsonPath('errors.name.0', 'agents.custom.limit');

        $sales = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->actingAs($sales)->postJson('/api/v1/agents/custom', $this->payload(['name' => 'مندوب']))->assertForbidden();
        $this->actingAs($sales)->postJson('/api/v1/agents/custom/'.CustomAgent::withoutGlobalScopes()->first()->uuid.'/pause')->assertForbidden();
    }

    public function test_another_company_cannot_see_change_pause_run_or_delete_an_agent(): void
    {
        $id = $this->make();
        $other = $this->provisionTenant('Other Co');
        $this->make(['name' => 'وكيل الشركة الثانية'], $other);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk();

        $this->actingAs($other['admin'])->getJson('/api/v1/agents/custom')->assertOk()->assertJsonCount(1, 'data.agents')->assertJsonPath('data.agents.0.name', 'وكيل الشركة الثانية');
        $this->actingAs($other['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->assertNotFound();
        $this->actingAs($other['admin'])->patchJson("/api/v1/agents/custom/{$id}", $this->payload(['name' => 'سرقة']))->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/agents/custom/{$id}/pause")->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertNotFound();
        $this->actingAs($other['admin'])->deleteJson("/api/v1/agents/custom/{$id}")->assertNotFound();

        $mine = CustomAgent::withoutGlobalScopes()->where('uuid', $id)->first();
        $this->assertFalse($mine->is_paused);
        $this->assertSame('مراقب الحملات', $mine->name);
        $this->assertSame(1, CustomAgentRun::withoutGlobalScopes()->where('custom_agent_id', $mine->id)->count());
    }

    public function test_a_paused_agent_does_not_run_even_by_hand_and_resuming_lets_it_run(): void
    {
        $id = $this->make();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/pause")->assertOk()->assertJsonPath('data.agent.is_paused', true);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk()
            ->assertJsonPath('data.run.outcome', 'skipped')->assertJsonPath('data.run.reason', 'paused');

        // The timetable skips it too.
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame(0, CustomAgentRun::withoutGlobalScopes()->where('outcome', '!=', 'skipped')->count());

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/resume")->assertOk()->assertJsonPath('data.agent.is_paused', false);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk()->assertJsonPath('data.run.outcome', 'quiet')->assertJsonPath('data.run.engine', 'rules');
    }

    public function test_the_daily_cap_stops_a_runaway_and_says_why(): void
    {
        $id = $this->make();

        foreach (range(1, CustomAgentGuardrails::DAILY_RUNS) as $i) {
            $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk()->assertJsonPath('data.run.reason', null);
        }

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk()
            ->assertJsonPath('data.run.outcome', 'skipped')->assertJsonPath('data.run.reason', 'daily_cap');
        $this->actingAs($this->t['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->assertOk()->assertJsonCount(CustomAgentGuardrails::DAILY_RUNS + 1, 'data.runs');
    }

    public function test_a_recommending_agent_only_reports_and_an_automatic_one_files_a_proposal_that_waits(): void
    {
        Http::fake();
        $this->wastefulCampaign();
        $recommend = $this->make();
        $auto = $this->make(['name' => 'آلي', 'mode' => 'auto']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$recommend}/run")->assertOk()
            ->assertJsonPath('data.run.outcome', 'ok')->assertJsonPath('data.run.proposals', 0)->assertJsonPath('data.run.tools.0', 'analyze_campaigns');
        $this->assertSame(0, $this->asTenant($this->t['tenant'], fn () => ActionProposal::count()));

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$auto}/run")->assertOk()->assertJsonPath('data.run.proposals', 1);

        $this->asTenant($this->t['tenant'], function () {
            $proposal = ActionProposal::first();
            $this->assertSame('pending', $proposal->status, 'An automatic agent changed an ad account instead of asking.');
            $this->assertSame('active', Campaign::first()->status);
        });

        Http::assertNothingSent();
    }

    public function test_a_schedule_runs_when_due_and_a_repeat_finding_is_not_announced_twice(): void
    {
        $this->travelTo('2026-12-23 06:05:00'); // 09:05 in Riyadh; before the data, so snapshots and leads are dated by it, not by the real day
        $this->wastefulCampaign();
        $this->make(['name' => 'يومي', 'trigger' => 'schedule', 'cadence' => 'daily', 'hour' => 9]);

        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame(1, CustomAgentRun::withoutGlobalScopes()->where('trigger', 'schedule')->count());

        // Same tick again: not due.
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame(1, CustomAgentRun::withoutGlobalScopes()->where('trigger', 'schedule')->count());

        $this->assertTrue(DB::table('notifications')->where('data', 'like', '%custom%')->exists(), 'The manager was not told.');
    }

    public function test_a_condition_agent_runs_only_when_its_condition_holds(): void
    {
        $this->make(['name' => 'عند الخطر', 'trigger' => 'condition', 'condition' => 'bad_finding']);
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame(0, CustomAgentRun::withoutGlobalScopes()->count(), 'It ran with nothing wrong.');

        $this->wastefulCampaign();
        Cache::flush();
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame(1, CustomAgentRun::withoutGlobalScopes()->where('trigger', 'condition')->count());
    }

    public function test_with_a_model_the_agent_still_cannot_use_a_tool_it_was_not_given(): void
    {
        config(['services.anthropic.key' => 'test-key-not-real']);
        Http::fake(['*' => Http::sequence()
            ->push(['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'propose_action', 'input' => ['action' => 'pause', 'reason' => 'x']]], 'stop_reason' => 'tool_use'])
            ->push(['content' => [['type' => 'text', 'text' => 'لا شيء جديد.']], 'stop_reason' => 'end_turn'])]);
        $id = $this->make();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk()
            ->assertJsonPath('data.run.engine', 'ai')->assertJsonPath('data.run.note', 'لا شيء جديد.')->assertJsonPath('data.run.tools', []);
        $this->assertSame(0, $this->asTenant($this->t['tenant'], fn () => ActionProposal::count()));
    }
}
