<?php

namespace App\Domain\Automation;

use App\Models\AutomationRule;
use App\Models\Lead;

/**
 * One rule against ONE lead, as it is right now: which conditions held, and what each action would do.
 *
 * Read-only by construction — it asks the evaluator and the guardrails, which only read, and never calls
 * the executor, the sender, the queue or the log. The rule's mode, its daily ceiling and the lead's own
 * state are reported as they would apply, so "would it run" has the same answer here as at the real event.
 */
class RuleDryRun
{
    private const MESSAGES = ['send_whatsapp', 'send_email', 'ask_qualification', 'request_appointment', 'start_nurture'];

    public function __construct(private ConditionEvaluator $evaluator, private Guardrails $guardrails) {}

    /** @return array<string,mixed> */
    public function run(AutomationRule $rule, Lead $lead, array $context = []): array
    {
        $match = $rule->condition_match ?? ConditionEvaluator::MATCH_ALL;
        $conditions = collect($rule->conditions ?? [])->values()->map(function (array $condition, int $i) use ($lead, $context) {
            $verdict = $this->evaluator->evaluate($lead, [$condition], $context, ConditionEvaluator::MATCH_ALL);

            return [
                'index' => $i,
                'passed' => $verdict['matched'],
                'group' => isset($condition['group']) ? $condition['group'] : null,
                'field' => $condition['field'] ?? null,
                'operator' => $condition['operator'] ?? null,
                'value' => $condition['value'] ?? null,
                'reason' => $verdict['reason'],
            ];
        })->all();

        $overall = $this->evaluator->evaluate($lead, $rule->conditions ?? [], $context, $match);
        $branch = $overall['matched'] ? 'then' : (empty($rule->else_actions) ? 'none' : 'else');
        $actions = $branch === 'then' ? (array) $rule->actions : ($branch === 'else' ? (array) $rule->else_actions : []);
        $mode = $rule->mode ?: AutomationRule::MODE_AUTO;
        $cap = RuleDailyCap::state($rule);
        $closed = (bool) $lead->status?->isClosed();

        $steps = collect($actions)->values()->map(function (array $action, int $i) use ($lead, $mode) {
            $type = (string) ($action['type'] ?? '');
            $delay = (int) ($action['delay_minutes'] ?? 0);
            $effect = $mode === AutomationRule::MODE_AUTO ? 'run' : ($mode === AutomationRule::MODE_MONITOR ? 'log_only' : 'ask_owner');
            $guard = null;

            $channel = match (true) {
                in_array($type, self::MESSAGES, true) => $type === 'send_email' ? 'email' : 'whatsapp',
                $type === 'share_file' && ($action['send'] ?? true) => ($action['channel'] ?? 'whatsapp') === 'email' ? 'email' : 'whatsapp',
                default => null,
            };

            if ($channel !== null && $effect === 'run') {
                $verdict = $this->guardrails->check($lead, $channel, $action);
                $guard = $verdict['verdict'] === Guardrails::ALLOW ? null : ['verdict' => $verdict['verdict'], 'code' => $verdict['code'], 'reason' => $verdict['reason'], 'until' => $verdict['until']?->toIso8601String()];
            }

            return [
                'index' => $i,
                'type' => $type,
                'text' => ActionWords::for($action),
                'channel' => $channel,
                'delay_minutes' => $delay,
                'effect' => $delay > 0 && $effect === 'run' ? 'wait' : $effect,
                'held' => $guard,
            ];
        })->all();

        return [
            'lead' => ['id' => $lead->uuid, 'name' => $lead->full_name, 'status' => $lead->status?->value],
            'trigger' => $rule->trigger,
            'mode' => $mode,
            'match' => $match,
            'conditions' => $conditions,
            'matched' => $overall['matched'],
            'branch' => $branch,
            'steps' => $steps,
            'cap' => $cap + ['reached' => $cap['cap'] !== null && $cap['used'] >= $cap['cap']],
            'lead_closed' => $closed,
            'sends_nothing' => true,
        ];
    }
}
