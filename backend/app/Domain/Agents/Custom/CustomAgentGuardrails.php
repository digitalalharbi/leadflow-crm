<?php

namespace App\Domain\Agents\Custom;

use App\Domain\Agents\AgentToolbox;
use App\Models\CustomAgent;
use App\Models\CustomAgentRun;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Validation\ValidationException;

/**
 * The limits of an agent a workspace writes, enforced where it is saved and where it runs.
 *
 * The screen offers the same choices, but nothing here trusts it: a tool outside the whitelist, an automatic agent
 * with nothing to act on, a seventh agent or a run past the daily cap is refused by the server whatever was sent.
 */
final class CustomAgentGuardrails
{
    public const MAX_AGENTS = 5;

    public const DAILY_RUNS = 6;

    /** Minutes between two condition-triggered runs of the same agent. */
    public const CONDITION_GAP_MINUTES = 60;

    public const TRIGGERS = ['manual', 'schedule', 'condition'];

    public const MODES = ['recommend', 'auto'];

    public const CADENCES = ['hourly', 'daily', 'weekly'];

    /** condition => the analysis finding that makes it true (null = any serious one) */
    public const CONDITIONS = ['bad_finding' => null, 'quality_drop' => 'quality_drop', 'spend_spike' => 'spend_spike'];

    /** @return array<string, mixed> the rules for a validator */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'role' => ['required', 'string', 'min:10', 'max:600'],
            'tools' => ['required', 'array', 'min:1', 'max:6'],
            'tools.*' => ['string', 'in:'.implode(',', AgentToolbox::CUSTOM_TOOLS)],
            'trigger' => ['required', 'in:'.implode(',', self::TRIGGERS)],
            'cadence' => ['required_if:trigger,schedule', 'nullable', 'in:'.implode(',', self::CADENCES)],
            'hour' => ['nullable', 'integer', 'between:0,23'],
            'weekday' => ['nullable', 'integer', 'between:0,6'],
            'condition' => ['required_if:trigger,condition', 'nullable', 'in:'.implode(',', array_keys(self::CONDITIONS))],
            'mode' => ['required', 'in:'.implode(',', self::MODES)],
        ];
    }

    /**
     * What is saved from a validated request, or a refusal.
     *
     * @return array<string, mixed>
     */
    public static function attributes(array $data, ?CustomAgent $existing = null): array
    {
        $tools = array_values(array_unique($data['tools']));

        if ($data['mode'] === 'auto' && ! in_array('analyze_campaigns', $tools, true)) {
            throw ValidationException::withMessages(['mode' => 'agents.custom.autoNeedsAnalysis']);
        }

        $count = CustomAgent::query()->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->count();

        if ($existing === null && $count >= self::MAX_AGENTS) {
            throw ValidationException::withMessages(['name' => 'agents.custom.limit']);
        }

        $taken = CustomAgent::query()->where('name', $data['name'])->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'agents.custom.nameTaken']);
        }

        $config = match ($data['trigger']) {
            'schedule' => array_filter(['cadence' => $data['cadence'], 'hour' => (int) ($data['hour'] ?? 9), 'weekday' => $data['cadence'] === 'weekly' ? (int) ($data['weekday'] ?? 0) : null], fn ($v) => $v !== null),
            'condition' => ['condition' => $data['condition']],
            default => null,
        };

        return [
            'name' => trim($data['name']),
            'role' => trim($data['role']),
            'tools' => $tools,
            'trigger' => $data['trigger'],
            'trigger_config' => $config,
            'mode' => $data['mode'],
        ];
    }

    /** Why this agent may not run right now, or null when it may. */
    public static function refusal(CustomAgent $agent): ?string
    {
        if ($agent->is_paused) {
            return 'paused';
        }

        $today = CustomAgentRun::query()->where('custom_agent_id', $agent->id)->where('outcome', '!=', 'skipped')->where('created_at', '>=', WorkspaceDay::start())->count();

        return $today >= self::DAILY_RUNS ? 'daily_cap' : null;
    }

    /** Whether a scheduled agent is due: its last scheduled moment is after its last run, so a missed tick runs once. */
    public static function due(CustomAgent $agent, CarbonImmutable $now): bool
    {
        $config = $agent->trigger_config ?? [];
        $hour = (int) ($config['hour'] ?? 9);
        $cron = match ($config['cadence'] ?? 'daily') {
            'hourly' => '0 * * * *',
            'weekly' => "0 {$hour} * * ".(int) ($config['weekday'] ?? 0),
            default => "0 {$hour} * * *",
        };
        $previous = CarbonImmutable::instance((new CronExpression($cron))->getPreviousRunDate($now->toDateTime(), 0, true, $now->timezoneName));

        return $agent->last_run_at === null
            ? $previous->greaterThan($now->subMinutes(15))
            : $previous->greaterThan(CarbonImmutable::instance($agent->last_run_at));
    }
}
