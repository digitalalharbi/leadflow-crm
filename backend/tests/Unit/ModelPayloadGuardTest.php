<?php

namespace Tests\Unit;

use App\Domain\Agents\Brain\AgentBrain;
use App\Domain\Agents\Brain\BrainReply;
use App\Domain\Agents\Brain\GuardedBrain;
use App\Domain\Agents\ModelPayloadGuard;
use App\Domain\Agents\ModelPayloadRefused;
use PHPUnit\Framework\TestCase;

/** The last gate before an outside model: money, names and contact details do not pass. */
class ModelPayloadGuardTest extends TestCase
{
    public function test_a_tool_result_keeps_counts_and_ids_and_loses_money_and_names(): void
    {
        $out = ModelPayloadGuard::result([
            'days' => 30,
            'totals' => ['spend' => 12345, 'leads' => 40, 'qualified' => 9, 'cpql' => 1371, 'roas' => 3.2, 'revenue' => 90000],
            'rows' => [['id' => 7, 'name' => 'حملة سرية', 'platform' => 'meta', 'spend' => 500, 'leads' => 4, 'qualified_rate' => 22.5]],
            'rules' => ['target_cpl_minor' => 4000, 'blackout_days' => [], 'forbidden_words' => ['x']],
        ]);

        $json = json_encode($out, JSON_UNESCAPED_UNICODE);
        $this->assertSame(40, $out['totals']['leads']);
        $this->assertSame(9, $out['totals']['qualified']);
        $this->assertSame(7, $out['rows'][0]['id']);
        $this->assertSame('meta', $out['rows'][0]['platform']);
        foreach (['حملة سرية', 'spend', 'cpql', 'roas', 'revenue', 'target_cpl_minor', '12345', '90000'] as $gone) {
            $this->assertStringNotContainsString($gone, $json);
        }
    }

    public function test_a_phone_or_an_email_in_outgoing_text_is_masked(): void
    {
        [, $messages] = ModelPayloadGuard::outgoing([['type' => 'text', 'text' => 'اتصل 0501234567']], [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'راسل a@b.co أو +966 50 123 4567']]]]);

        $this->assertSame('راسل [email] أو [phone]', $messages[0]['content'][0]['text']);
    }

    public function test_a_money_field_in_the_data_is_refused_and_the_model_is_never_called(): void
    {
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

                return new BrainReply('x', [], [], 'end_turn', [], 'm');
            }
        };

        $this->expectException(ModelPayloadRefused::class);
        try {
            (new GuardedBrain($brain))->think('analyst', [], [['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => '1', 'content' => '<data>{"totals":{"spend_minor":5}}</data>']]]], []);
        } finally {
            $this->assertSame(0, $brain->calls);
        }
    }

    public function test_the_models_own_earlier_turn_is_not_searched(): void
    {
        [, $messages] = ModelPayloadGuard::outgoing([], [['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => '1', 'name' => 'propose_action', 'input' => ['daily_budget_minor' => 5]]]]]);

        $this->assertSame(5, $messages[0]['content'][0]['input']['daily_budget_minor']);
    }

    public function test_counts_pass_and_words_are_limited_to_fixed_keys(): void
    {
        ModelPayloadGuard::assertCounts(['open_leads' => 4, 'findings' => [['rule' => 'stalled', 'count' => 2, 'share_of_open_percent' => 12.5, 'largest_parts' => [['kind' => 'source', 'count' => 1, 'source' => 'meta']]]]]);
        $this->expectException(ModelPayloadRefused::class);
        ModelPayloadGuard::assertCounts(['campaign' => 'حملة سرية']);
    }
}
