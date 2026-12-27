<?php

namespace App\Domain\Automation;

use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Support\WorkspaceDay;
use Illuminate\Support\Facades\DB;

/**
 * What the rules have actually been doing.
 *
 * The automation screen could list twelve enabled rules and tell a workspace
 * nothing about whether any of them fires. The common complaint is not that a
 * rule did something wrong — it is that a rule did nothing at all, quietly,
 * for a month, and the first anybody knew was a customer who never got called.
 *
 * So the question this answers is "is it working", and the honest version of
 * that has three parts: how often rules run, how often they apply rather than
 * skip, and which rules carry the load.
 */
class AutomationInsights
{
    /**
     * Runs per day, split by outcome.
     *
     * Skips are shown, not hidden. A day of two hundred skipped runs and no
     * applications is a workspace whose conditions no longer match its leads —
     * which looks identical to a quiet day if you only plot what applied.
     *
     * @return array<int, array{date:string, applied:int, skipped:int, failed:int}>
     */
    public function daily(int $days = 30): array
    {
        $from = WorkspaceDay::daysAgo($days - 1);

        $rows = AutomationRun::query()
            ->where('created_at', '>=', $from)
            ->selectRaw(WorkspaceDay::sqlDay('created_at').' as day, outcome, count(*) as total')
            ->groupBy(DB::raw(WorkspaceDay::sqlDay('created_at')), 'outcome')
            ->get()
            ->groupBy('day');

        return collect(WorkspaceDay::lastDays($days))
            ->map(function (string $day) use ($rows) {
                $forDay = $rows->get($day, collect());

                $count = fn (string $outcome) => (int) ($forDay->firstWhere('outcome', $outcome)->total ?? 0);

                return [
                    'date' => $day,
                    'applied' => $count('applied'),
                    'skipped' => $count('skipped'),
                    'failed' => $count('failed'),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The rules doing the work, busiest first.
     *
     * A rule that has never applied is the interesting row here, so rules with
     * no applications are kept rather than filtered out — the list exists to
     * surface the ones somebody should look at.
     *
     * @return array<int, array{rule:string, applied:int, skipped:int, failed:int}>
     */
    public function byRule(int $days = 30, int $limit = 10): array
    {
        $from = now()->subDays($days - 1)->startOfDay();

        return AutomationRun::query()
            ->where('automation_runs.created_at', '>=', $from)
            ->join('automation_rules', 'automation_rules.id', '=', 'automation_runs.automation_rule_id')
            ->groupBy('automation_rules.id', 'automation_rules.name')
            ->selectRaw(
                'automation_rules.name as rule,'.
                " count(*) filter (where outcome = 'applied') as applied,".
                " count(*) filter (where outcome = 'skipped') as skipped,".
                " count(*) filter (where outcome = 'failed') as failed"
            )
            ->orderByRaw('count(*) desc')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'rule' => (string) $row->rule,
                'applied' => (int) $row->applied,
                'skipped' => (int) $row->skipped,
                'failed' => (int) $row->failed,
            ])
            ->all();
    }

    /**
     * What a person would otherwise have done: an estimate, called one, from weights anybody can read in
     * config('platform.manual_action_minutes'). Read from the action log, so only what was really carried
     * out counts: not a rule watching in monitor mode, a recommendation or a skipped step.
     *
     * @return array{actions:int, minutes:int}
     */
    public function estimatedManual($from): array
    {
        $weights = (array) config('platform.manual_action_minutes');
        $done = AutomationActionLog::query()
            ->where('happened_at', '>=', $from)
            ->where('mode', AutomationRule::MODE_AUTO)
            ->whereIn('result', [AutomationActionLog::COMPLETED, AutomationActionLog::RECOVERED])
            ->whereIn('action_type', array_keys($weights))
            ->toBase()->selectRaw('action_type, count(*) as total')->groupBy('action_type')->pluck('total', 'action_type');

        return [
            'actions' => (int) $done->sum(),
            'minutes' => (int) $done->map(fn ($total, $type) => $total * $weights[$type])->sum(),
        ];
    }

    /**
     * The headline: how much work the rules took off the team.
     *
     * Counted as actions carried out, not runs — a run that considered a rule
     * and skipped it saved nobody anything, and counting it would let the
     * number grow while the product did less.
     */
    public function summary(int $days = 30): array
    {
        $from = now()->subDays($days - 1)->startOfDay();

        // Aggregated in the database: loading every run with its JSON just to count it was the heaviest read on the page.
        $row = AutomationRun::query()->toBase()->where('created_at', '>=', $from)->selectRaw(
            "count(*) as runs, count(*) filter (where outcome = 'applied') as applied, count(*) filter (where outcome = 'failed') as failed,"
            ." coalesce(sum(case when jsonb_typeof(applied_actions) = 'array' then jsonb_array_length(applied_actions) else 0 end) filter (where outcome = 'applied'), 0) as actions"
        )->first();

        return [
            'runs' => (int) $row->runs,
            'applied' => (int) $row->applied,
            'failed' => (int) $row->failed,
            'actions' => (int) $row->actions,
            'estimated_manual' => $this->estimatedManual($from),
            'days' => $days,
        ];
    }
}
