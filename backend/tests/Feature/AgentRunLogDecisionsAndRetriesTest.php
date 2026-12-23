<?php

namespace Tests\Feature;

use App\Domain\Agents\CampaignAgent;
use App\Domain\Notifications\AlertKinds;
use App\Models\ActionProposal;
use App\Models\Campaign;
use App\Models\CustomAgent;
use App\Models\CustomAgentRun;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * An agent's run log shows what the run filed and lets a person decide it (through the approval inbox, which checks
 * the person again), and a failed unattended run is tried again and then announced once.
 * Tenant isolation: test_another_company_never_sees_or_decides_a_run_s_proposals.
 */
class AgentRunLogDecisionsAndRetriesTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Run Log Co');
    }

    private function agent(array $with = [], ?array $tenant = null): string
    {
        return $this->actingAs(($tenant ?? $this->t)['admin'])->postJson('/api/v1/agents/custom', $with + [
            'name' => 'آلي', 'role' => 'راقب الحملات وقدّم اقتراحاتك للموافقة.', 'tools' => ['analyze_campaigns'], 'trigger' => 'manual', 'mode' => 'auto',
        ])->assertCreated()->json('data.agent.id');
    }

    private function wasteful(array $t): void
    {
        $this->asTenant($t['tenant'], function () {
            Integration::create(['provider' => 'meta', 'name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 'tok'], 'is_active' => true]);
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => 'c'.uniqid(), 'name' => 'حملة تصرف', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]);

            foreach (range(0, 6) as $d) {
                MetricSnapshot::create(['campaign_id' => $campaign->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => now()->subDays($d)->toDateString(), 'spend_minor' => 10000, 'impressions' => 1000, 'clicks' => 20]);
            }

            foreach (range(0, 11) as $i) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new']);
                DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $campaign->id]);
            }
        });
    }

    public function test_the_run_log_lists_what_the_run_filed_and_a_manager_rejects_it_from_there(): void
    {
        Http::fake();
        $this->wasteful($this->t);
        $id = $this->agent();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk()->assertJsonPath('data.run.proposals', 1);

        $log = $this->actingAs($this->t['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->assertOk();
        $log->assertJsonCount(1, 'data.runs.0.items')->assertJsonPath('data.runs.0.items.0.status', 'pending')->assertJsonPath('data.runs.0.items.0.action', 'pause');
        $proposal = $log->json('data.runs.0.items.0.id');

        $this->actingAs($this->t['admin'])->postJson("/api/v1/action-proposals/{$proposal}/reject")->assertOk()->assertJsonPath('data.proposal.status', 'rejected');
        $this->actingAs($this->t['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->assertJsonPath('data.runs.0.items.0.status', 'rejected');
        $this->assertSame('active', $this->asTenant($this->t['tenant'], fn () => Campaign::first()->status), 'A rejected proposal changed the campaign.');
        Http::assertNothingSent();
    }

    public function test_a_person_without_the_right_neither_sees_the_log_nor_decides_its_proposals(): void
    {
        Http::fake();
        $this->wasteful($this->t);
        $id = $this->agent();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk();
        $proposal = $this->actingAs($this->t['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->json('data.runs.0.items.0.id');

        $sales = $this->asTenant($this->t['tenant'], fn () => User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => 'sales']));

        $this->actingAs($sales)->getJson("/api/v1/agents/custom/{$id}/runs")->assertForbidden();
        $this->actingAs($sales)->postJson("/api/v1/action-proposals/{$proposal}/approve")->assertForbidden();
        $this->actingAs($sales)->postJson("/api/v1/action-proposals/{$proposal}/reject")->assertForbidden();
        $this->assertSame('pending', $this->asTenant($this->t['tenant'], fn () => ActionProposal::first()->status));
    }

    public function test_another_company_never_sees_or_decides_a_run_s_proposals(): void
    {
        Http::fake();
        $this->wasteful($this->t);
        $id = $this->agent();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$id}/run")->assertOk();
        $proposal = $this->actingAs($this->t['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->json('data.runs.0.items.0.id');

        $other = $this->provisionTenant('Other Run Co');
        $this->wasteful($other);
        $otherId = $this->agent(['name' => 'آلي ثاني'], $other);
        $this->actingAs($other['admin'])->postJson("/api/v1/agents/custom/{$otherId}/run")->assertOk();

        $this->actingAs($other['admin'])->getJson("/api/v1/agents/custom/{$id}/runs")->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/action-proposals/{$proposal}/approve")->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/action-proposals/{$proposal}/reject")->assertNotFound();

        // Their own log lists their own proposal only.
        $theirs = $this->actingAs($other['admin'])->getJson("/api/v1/agents/custom/{$otherId}/runs")->assertOk();
        $theirs->assertJsonCount(1, 'data.runs.0.items');
        $this->assertNotSame($proposal, $theirs->json('data.runs.0.items.0.id'));
        $this->assertSame('pending', $this->asTenant($this->t['tenant'], fn () => ActionProposal::first()->status));
    }

    private function failingAgent(): CustomAgent
    {
        $this->mock(CampaignAgent::class, fn ($m) => $m->shouldReceive('act')->andThrow(new RuntimeException('provider down')));
        $id = $this->agent(['trigger' => 'schedule', 'cadence' => 'hourly']);

        return CustomAgent::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();
    }

    public function test_a_failed_scheduled_run_is_tried_twice_more_and_then_announced_once(): void
    {
        $agent = $this->failingAgent();
        $this->travelTo('2026-12-23 06:05:00');

        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $agent->refresh();
        $this->assertSame(1, $agent->retry_count);
        $this->assertTrue($agent->retry_at->equalTo(now()->addMinutes(10)));
        $this->assertSame(0, DB::table('notifications')->where('data', 'like', '%agent_failed%')->count(), 'Told before the retries were spent.');

        // Not yet: the clock has not reached the retry.
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame(1, CustomAgentRun::withoutGlobalScopes()->count());

        $this->travelTo(now()->addMinutes(11));
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $agent->refresh();
        $this->assertSame(2, $agent->retry_count);
        $this->assertTrue($agent->retry_at->equalTo(now()->addMinutes(60)));

        $this->travelTo(now()->addMinutes(61));
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $agent->refresh();
        $this->assertSame(0, $agent->retry_count);
        $this->assertNull($agent->retry_at);

        $runs = CustomAgentRun::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame(['schedule', 'retry', 'retry'], $runs->pluck('trigger')->all());
        $this->assertSame(['failed', 'failed', 'failed'], $runs->pluck('outcome')->all());
        $told = DB::table('notifications')->where('data', 'like', '%agent_failed%')->count();
        $this->assertGreaterThan(0, $told, 'The managers were never told.');

        // The day's one message: another failure the same day adds nothing.
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();
        $this->assertSame($told, DB::table('notifications')->where('data', 'like', '%agent_failed%')->count());
    }

    public function test_a_retry_that_works_clears_the_clock_and_tells_nobody(): void
    {
        $agent = $this->failingAgent();
        $this->travelTo('2026-12-23 06:05:00');
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();

        // The provider is back: a recommending agent has nothing to file and so nothing to fail on.
        $this->app->forgetInstance(CampaignAgent::class);
        $agent->forceFill(['mode' => 'recommend'])->save();

        $this->travelTo(now()->addMinutes(11));
        $this->artisan('leadflow:run-custom-agents')->assertSuccessful();

        $agent->refresh();
        $this->assertSame(0, $agent->retry_count);
        $this->assertNull($agent->retry_at);
        $this->assertSame(0, DB::table('notifications')->where('data', 'like', '%agent_failed%')->count());
    }

    public function test_a_persons_own_failed_run_is_not_retried_or_announced(): void
    {
        $agent = $this->failingAgent();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/agents/custom/{$agent->uuid}/run")->assertOk()->assertJsonPath('data.run.outcome', 'failed');

        $agent->refresh();
        $this->assertSame(0, $agent->retry_count);
        $this->assertNull($agent->retry_at);
    }

    public function test_the_agent_failure_alert_has_a_category_a_person_can_choose(): void
    {
        $this->assertSame('automation_failure', AlertKinds::categoryOf('agent_failed'));
    }
}
