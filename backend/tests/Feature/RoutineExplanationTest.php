<?php

namespace Tests\Feature;

use App\Domain\Agents\Brain\AgentBrain;
use App\Domain\Agents\Brain\BrainFactory;
use App\Domain\Agents\Brain\BrainReply;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A routine run says what it did in the rules' words; when a model is connected it adds two sentences from counts only,
 * with the list behind each number. It never sees a customer, and another workspace's run never reads this one's.
 */
class RoutineExplanationTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private object $brain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Routine A');
        $this->b = $this->provisionTenant('Routine B');
    }

    private function brain(?string $text, string $state = 'ready'): void
    {
        $this->brain = new class($text, $state) implements AgentBrain
        {
            public array $seen = [];

            public function __construct(private ?string $text, private string $state) {}

            public function status(): array
            {
                return ['state' => $this->state, 'reason' => $this->state === 'ready' ? null : 'platform_closed'];
            }

            public function think(string $agent, array $system, array $messages, array $tools): BrainReply
            {
                $this->seen[] = $messages;

                return new BrainReply((string) $this->text, [], [], 'end_turn', [], 'fake-model');
            }
        };
        $factory = \Mockery::mock(BrainFactory::class);
        $factory->shouldReceive('make')->andReturn($this->brain);
        $this->app->instance(BrainFactory::class, $factory);
    }

    private function hotLead(array $t, string $name): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => $name, 'phone_normalized' => '+9665041'.self::uniqueDigits(5), 'status' => 'new', 'temperature' => 'hot']));
    }

    private function routine(array $t, string $routine): array
    {
        return $this->actingAs($t['admin'])->postJson("/api/v1/agents/routines/{$routine}/run")->assertOk()->json('data.thread');
    }

    public function test_without_a_model_the_run_reads_as_the_rules_wrote_it(): void
    {
        $this->hotLead($this->a, 'سرّي الاسم');
        $this->brain(null, 'blocked');

        $thread = $this->routine($this->a, 'hot_lead_review');

        $this->assertNull(collect($thread['messages'])->first(fn ($m) => ($m['data']['explained'] ?? false) === true));
        $this->assertStringContainsString('نُبّه', collect($thread['messages'])->pluck('content')->implode(' '));
    }

    public function test_with_a_model_the_run_gets_two_sentences_from_counts_and_a_list_for_each_number(): void
    {
        $this->hotLead($this->a, 'سرّي الاسم');
        $this->brain('{"explanation":"عميل حار واحد بلا مندوب ينتظر."}');

        $thread = $this->routine($this->a, 'hot_lead_review');

        $said = collect($thread['messages'])->first(fn ($m) => ($m['data']['explained'] ?? false) === true);
        $this->assertNotNull($said);
        $this->assertSame('عميل حار واحد بلا مندوب ينتظر.', $said['content']);
        $this->assertSame('sales', $said['agent']);
        $hot = collect($said['data']['sources'])->firstWhere('rule', 'hot_unassigned');
        $this->assertSame(1, $hot['count']);
        $this->assertSame('/leads?view=hot_unassigned', $hot['list']);
        // The list opens exactly the leads the number counts.
        $this->assertSame($hot['count'], $this->actingAs($this->a['admin'])->getJson('/api/v1'.$hot['list'].'&per_page=1')->json('meta.total'));
        $this->assertStringNotContainsString('سرّي الاسم', json_encode($this->brain->seen, JSON_UNESCAPED_UNICODE), 'the model sees counts, never a customer');
    }

    public function test_the_other_workspaces_run_counts_only_its_own_and_cannot_read_this_thread(): void
    {
        $this->hotLead($this->a, 'من ألفا');
        $this->brain('{"explanation":"لا شيء ينتظر."}');

        $mine = $this->routine($this->a, 'hot_lead_review');
        $theirs = $this->routine($this->b, 'hot_lead_review');

        $said = collect($theirs['messages'])->first(fn ($m) => ($m['data']['explained'] ?? false) === true);
        $this->assertSame(0, collect($said['data']['sources'])->firstWhere('rule', 'hot_unassigned')['count'], "A's hot lead is not B's");
        $this->actingAs($this->b['admin'])->getJson("/api/v1/agents/threads/{$mine['id']}")->assertNotFound();
    }

    public function test_the_follow_up_routine_is_explained_too_and_a_failing_model_changes_nothing(): void
    {
        $this->brain('{"explanation":"لا متابعات عالقة."}');
        $said = collect($this->routine($this->a, 'stale_lead_review')['messages'])->first(fn ($m) => ($m['data']['explained'] ?? false) === true);
        $this->assertSame('follow_up', $said['agent']);
        $this->assertSame(['stalled', 'overdue'], array_column($said['data']['sources'], 'rule'));

        $this->brain('not json');
        $plain = $this->routine($this->a, 'stale_lead_review');
        $this->assertNull(collect($plain['messages'])->first(fn ($m) => ($m['data']['explained'] ?? false) === true));
    }
}
