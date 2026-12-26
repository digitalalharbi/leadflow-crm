<?php

namespace Tests\Feature;

use App\Domain\Agents\AgentDirectory;
use App\Domain\Agents\Brain\AgentBrain;
use App\Domain\Agents\Brain\BrainFactory;
use App\Domain\Agents\Brain\BrainReply;
use App\Domain\Agents\RoutineModelPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The contract and the guard for what a routine may hand a language model. Routines that carry spend, budget or revenue
 * figures are held for the owner: with a model connected and ready, nothing is built or sent for them.
 */
class RoutineModelPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_routine_is_either_explained_from_counts_or_named_as_held_or_not_explained(): void
    {
        foreach (array_keys(AgentDirectory::ROUTINES) as $routine) {
            $this->assertContains(RoutineModelPolicy::stateOf($routine), ['allowed', 'owner_decision_pending', 'not_explained'], $routine);
        }

        $this->assertSame([], array_values(array_intersect(array_keys(RoutineModelPolicy::EXPLAINABLE), RoutineModelPolicy::HELD_FOR_OWNER)), 'a routine is never both');
        $this->assertSame([], array_values(array_diff(RoutineModelPolicy::HELD_FOR_OWNER, array_keys(AgentDirectory::ROUTINES))), 'held names are real routines');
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

        foreach (RoutineModelPolicy::HELD_FOR_OWNER as $routine) {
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
}
