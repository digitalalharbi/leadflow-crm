<?php

namespace Tests\Feature;

use App\Domain\Agents\AgentDirectory;
use App\Domain\Agents\Brain\AgentBrain;
use App\Domain\Agents\Brain\BrainFactory;
use App\Domain\Agents\Brain\BrainReply;
use App\Domain\Agents\Brain\GuardedBrain;
use App\Domain\Agents\ModelPayloadGuard;
use App\Domain\Agents\ModelPayloadRefused;
use App\Domain\Agents\RoutineModelPolicy;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The contract and the guard for what a routine may hand a language model. Owner decision, 26 December 2026: spend,
 * budget and revenue figures and customer data never go to an outside model. Those routines run inside the product only:
 * with a model connected and ready, nothing is built or sent for them. The routines that may be explained send whole counts.
 */
class RoutineModelPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_routine_is_either_explained_from_counts_or_named_as_held_or_not_explained(): void
    {
        foreach (array_keys(AgentDirectory::ROUTINES) as $routine) {
            $this->assertContains(RoutineModelPolicy::stateOf($routine), ['allowed', 'internal_only', 'not_explained'], $routine);
        }

        $this->assertSame([], array_values(array_intersect(array_keys(RoutineModelPolicy::EXPLAINABLE), RoutineModelPolicy::INTERNAL_ONLY)), 'a routine is never both');
        $this->assertSame([], array_values(array_diff(RoutineModelPolicy::INTERNAL_ONLY, array_keys(AgentDirectory::ROUTINES))), 'held names are real routines');
        $this->assertSame('not_explained', RoutineModelPolicy::stateOf('hourly_sync'));
    }

    public function test_the_held_routines_never_reach_a_ready_model(): void
    {
        $t = $this->provisionTenant('Policy A');
        $brain = new class implements AgentBrain
        {
            public int $calls = 0;

            public function status(): array
            {
                return ['state' => 'ready', 'reason' => null];
            }

            public function think(string $agent, array $system, array $messages, array $tools): BrainReply
            {
                $this->calls++;

                return new BrainReply('{"explanation":"x"}', [], [], 'end_turn', [], 'fake-model');
            }
        };
        $factory = \Mockery::mock(BrainFactory::class);
        $factory->shouldReceive('make')->andReturn($brain);
        $this->app->instance(BrainFactory::class, $factory);

        foreach (RoutineModelPolicy::INTERNAL_ONLY as $routine) {
            $thread = $this->actingAs($t['admin'])->postJson("/api/v1/agents/routines/{$routine}/run")->assertOk()->json('data.thread');
            $this->assertNull(collect($thread['messages'])->first(fn ($m) => ($m['data']['explained'] ?? false) === true), "{$routine} was explained by a model");
        }

        $this->assertSame(0, $brain->calls, 'no figure of a held routine reached the model');
    }

    public function test_the_counts_routines_send_no_money_word_to_the_model(): void
    {
        $t = $this->provisionTenant('Policy B');
        $sent = [];
        $brain = new class($sent) implements AgentBrain
        {
            public function __construct(public array &$sent) {}

            public function status(): array
            {
                return ['state' => 'ready', 'reason' => null];
            }

            public function think(string $agent, array $system, array $messages, array $tools): BrainReply
            {
                $this->sent[] = json_encode($messages, JSON_UNESCAPED_UNICODE);

                return new BrainReply('{"explanation":"x"}', [], [], 'end_turn', [], 'fake-model');
            }
        };
        $factory = \Mockery::mock(BrainFactory::class);
        $factory->shouldReceive('make')->andReturn($brain);
        $this->app->instance(BrainFactory::class, $factory);

        foreach (array_keys(RoutineModelPolicy::EXPLAINABLE) as $routine) {
            $this->actingAs($t['admin'])->postJson("/api/v1/agents/routines/{$routine}/run")->assertOk();
        }

        $this->assertNotSame([], $sent, 'the counts routines are explained');
        foreach ($sent as $payload) {
            $this->assertDoesNotMatchRegularExpression('/spend|budget|revenue|cost|amount|price|currency|\bSAR\b|cpl|roas/i', $payload);
        }
    }

    /** A workspace with a campaign that has a name, a budget and a week of spend, and a customer with a name and a phone. */
    private function seeded(array $t): void
    {
        $this->asTenant($t['tenant'], function () {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'sec1', 'name' => 'حملة سرية الصيف', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 987654]);
            foreach (range(0, 6) as $d) {
                MetricSnapshot::create(['campaign_id' => $c->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => now()->subDays($d)->toDateString(), 'spend_minor' => 123457, 'impressions' => 1000, 'clicks' => 20]);
            }
            Lead::create(['full_name' => 'عميل سري الاسم', 'phone_normalized' => '+96650'.self::uniqueDigits(7), 'status' => 'new', 'temperature' => 'hot', 'campaign_id' => $c->id]);
        });
    }

    /** A ready model that records everything it is sent, behind the real guard. */
    private function recordingModel(): object
    {
        $brain = new class implements AgentBrain
        {
            public int $calls = 0;

            /** @var list<string> */
            public array $sent = [];

            public function status(): array
            {
                return ['state' => 'ready', 'reason' => null];
            }

            public function think(string $agent, array $system, array $messages, array $tools): BrainReply
            {
                $this->calls++;
                $this->sent[] = json_encode([$system, $messages], JSON_UNESCAPED_UNICODE);

                return new BrainReply('{"explanation":"x"}', [], [], 'end_turn', [], 'fake-model');
            }
        };
        $factory = \Mockery::mock(BrainFactory::class);
        $factory->shouldReceive('make')->andReturn(new GuardedBrain($brain));
        $this->app->instance(BrainFactory::class, $factory);

        return $brain;
    }

    public function test_the_four_internal_routines_never_reach_a_model_even_with_spend_and_names_in_the_workspace(): void
    {
        $t = $this->provisionTenant('Policy C');
        $this->seeded($t);
        $brain = $this->recordingModel();

        $this->assertSame(['daily_analysis', 'budget_guard', 'creative_review', 'weekly_report'], RoutineModelPolicy::INTERNAL_ONLY);
        foreach (RoutineModelPolicy::INTERNAL_ONLY as $routine) {
            $this->assertSame('internal_only', RoutineModelPolicy::stateOf($routine));
            $this->actingAs($t['admin'])->postJson("/api/v1/agents/routines/{$routine}/run")->assertOk();
        }

        $this->assertSame(0, $brain->calls, 'nothing of an internal routine was sent');
    }

    public function test_what_the_counts_routines_send_has_no_amount_no_campaign_name_and_no_customer_data(): void
    {
        $t = $this->provisionTenant('Policy D');
        $this->seeded($t);
        $brain = $this->recordingModel();

        foreach (array_keys(RoutineModelPolicy::EXPLAINABLE) as $routine) {
            $this->actingAs($t['admin'])->postJson("/api/v1/agents/routines/{$routine}/run")->assertOk();
        }

        $this->assertGreaterThan(0, $brain->calls, 'the counts routines are explained');
        foreach ($brain->sent as $payload) {
            foreach (['حملة سرية الصيف', 'عميل سري الاسم', '987654', '123457', '+96650'] as $secret) {
                $this->assertStringNotContainsString($secret, $payload);
            }
            $this->assertDoesNotMatchRegularExpression('/"[a-z_]*(spend|budget|revenue|cost|amount|price|cpl|roas|_minor)[a-z_]*"\s*:/i', $payload);
        }
    }

    public function test_facts_that_are_not_counts_are_refused_before_they_are_built_into_a_request(): void
    {
        $this->expectException(ModelPayloadRefused::class);
        ModelPayloadGuard::assertCounts(['hot_without_owner' => 3, 'spend_minor' => 5000]);
    }
}
