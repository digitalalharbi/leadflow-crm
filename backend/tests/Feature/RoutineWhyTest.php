<?php

namespace Tests\Feature;

use App\Domain\Agents\AgentDirectory;
use App\Domain\Agents\RoutineWhy;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every routine leaves a "why" line: reason, counts and confidence, from the workspace's own data. Rules only: no model,
 * no amount of money, no customer's name.
 */
class RoutineWhyTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Why A');
        $this->b = $this->provisionTenant('Why B');
    }

    private function run_(array $t, string $routine): array
    {
        return $this->actingAs($t['admin'])->postJson("/api/v1/agents/routines/{$routine}/run")->assertOk()->json('data.thread');
    }

    private function whyOf(array $thread): ?array
    {
        return collect($thread['messages'])->first(fn ($m) => isset($m['data']['why']))['data']['why'] ?? null;
    }

    public function test_every_routine_says_why_without_a_model_or_an_amount(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'اسم سرّي', 'phone_normalized' => '+9665042'.self::uniqueDigits(5), 'status' => 'new', 'temperature' => 'hot']));

        foreach (array_keys(AgentDirectory::ROUTINES) as $routine) {
            $thread = $this->run_($this->a, $routine);
            $why = $this->whyOf($thread);

            $this->assertNotNull($why, "{$routine} left no why line");
            $this->assertSame($routine, $why['routine']);
            $this->assertNotSame('', $why['reason']);
            $this->assertFalse($why['uses_ai']);
            $this->assertContains($why['confidence'], ['high', 'medium', 'low']);
            foreach ($why['evidence'] as $count) {
                $this->assertIsInt($count, 'evidence is whole counts, never an amount');
            }
            $this->assertStringNotContainsString('اسم سرّي', json_encode($thread['messages'], JSON_UNESCAPED_UNICODE));
            $this->assertStringNotContainsString('spend', json_encode($why));
        }
    }

    public function test_confidence_follows_the_sample_size(): void
    {
        $this->assertSame('low', RoutineWhy::confidence(3));
        $this->assertSame('medium', RoutineWhy::confidence(15));
        $this->assertSame('high', RoutineWhy::confidence(50));
    }

    public function test_workspace_b_evidence_never_counts_workspace_a_data(): void
    {
        foreach (range(1, 3) as $i) {
            $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => "حار {$i}", 'phone_normalized' => '+9665043'.self::uniqueDigits(5), 'status' => 'new', 'temperature' => 'hot']));
        }

        $mine = $this->whyOf($this->run_($this->a, 'hot_lead_review'));
        $theirs = $this->whyOf($this->run_($this->b, 'hot_lead_review'));

        $this->assertSame(3, $mine['evidence']['hot_without_owner']);
        $this->assertSame(0, $theirs['evidence']['hot_without_owner'], "A's hot customers are not B's");
        $this->assertSame(0, $theirs['sample']);
    }
}
