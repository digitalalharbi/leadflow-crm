<?php

namespace App\Domain\Automation;

use App\Domain\Leads\LeadCounters;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Who a rule's conditions match RIGHT NOW.
 *
 * The one place that answers it: the builder's live count, the rule cards, and the Leads list the count opens
 * (`?rule_match=<rule>`) all call this, so the number on a card and the rows behind it cannot drift apart.
 * The pool is `LeadCounters` "open" over the viewer's own visible leads (the tenant scope is the model's), judged
 * by the same {@see ConditionEvaluator} the engine uses. Read-only: nothing is sent, queued, logged or changed.
 *
 * The count is exact: every open lead is judged, newest first, in chunks (never all in memory at once). Only past
 * a very large workspace ({@see self::ceiling()}) does the answer say "at least" (`capped`) instead of pretending
 * to be exact; `scanned` is how many were judged.
 */
class RuleMatcher
{
    /** Open leads judged before the answer turns into "at least". Far above any workspace on the plan today. */
    public const DEFAULT_CEILING = 20000;

    private const CHUNK = 500;

    public function __construct(private ConditionEvaluator $evaluator) {}

    public static function ceiling(): int
    {
        return max(1, (int) config('leadflow.rule_match_ceiling', self::DEFAULT_CEILING));
    }

    /** @return Builder<Lead> */
    public function pool(User $user): Builder
    {
        return Lead::query()->visibleTo($user)->whereRaw(LeadCounters::rule('open'));
    }

    /**
     * Judge every open lead of the viewer, newest first, handing each to `$each`. Stops past the ceiling.
     *
     * @param  callable(Lead):void  $each
     * @return array{scanned:int, capped:bool}
     */
    private function scan(User $user, callable $each): array
    {
        $ceiling = self::ceiling();
        $scanned = 0;
        $capped = false;

        $this->pool($user)->with(['project:id,uuid', 'assignee:id,uuid'])
            ->chunkByIdDesc(self::CHUNK, function ($leads) use (&$scanned, &$capped, $ceiling, $each) {
                foreach ($leads as $lead) {
                    if ($scanned >= $ceiling) {
                        $capped = true;

                        return false;
                    }

                    $each($lead);
                    $scanned++;
                }

                return true;
            }, 'leads.id', 'id');

        return ['scanned' => $scanned, 'capped' => $capped];
    }

    /**
     * @param  array<int,array<string,mixed>>  $conditions
     * @return array{count:int, scanned:int, capped:bool, ids:list<int>, examples:list<array{id:string,full_name:string,status:?string}>}
     */
    public function run(array $conditions, string $match, User $user, int $examples = 5): array
    {
        $ids = [];
        $shown = [];

        $scan = $this->scan($user, function (Lead $lead) use ($conditions, $match, $examples, &$ids, &$shown) {
            if (! $this->evaluator->evaluate($lead, $conditions, [], $match)['matched']) {
                return;
            }

            $ids[] = (int) $lead->id;

            if (count($shown) < $examples) {
                $shown[] = ['id' => $lead->uuid, 'full_name' => $lead->full_name, 'status' => $lead->status?->value];
            }
        });

        return ['count' => count($ids), 'scanned' => $scan['scanned'], 'capped' => $scan['capped'], 'ids' => $ids, 'examples' => $shown];
    }

    /** @return array{count:int, scanned:int, capped:bool, ids:list<int>, examples:list<array{id:string,full_name:string,status:?string}>} */
    public function forRule(AutomationRule $rule, User $user, int $examples = 5): array
    {
        return $this->run((array) ($rule->conditions ?? []), $rule->condition_match ?? ConditionEvaluator::MATCH_ALL, $user, $examples);
    }

    /**
     * Every rule's count for the board, cached for a minute per viewer: a screen of twenty cards must not rescan
     * the leads twenty times, and a count that is a minute old is still a "right now" for a board. One pass over
     * the leads judges every rule.
     *
     * @return array{counts:array<string,array{count:int,capped:bool}>, scanned:int, capped:bool}
     */
    public function boardCounts(User $user): array
    {
        $tenant = (int) $user->tenant_id;
        $key = "rule-match-board:{$tenant}:{$user->id}";

        return Cache::remember($key, 60, function () use ($user) {
            $rules = AutomationRule::query()->get();
            $tally = [];

            $scan = $this->scan($user, function (Lead $lead) use ($rules, &$tally) {
                foreach ($rules as $rule) {
                    if ($this->evaluator->evaluate($lead, (array) ($rule->conditions ?? []), [], $rule->condition_match ?? ConditionEvaluator::MATCH_ALL)['matched']) {
                        $tally[$rule->uuid] = ($tally[$rule->uuid] ?? 0) + 1;
                    }
                }
            });

            $counts = [];

            foreach ($rules as $rule) {
                $counts[$rule->uuid] = ['count' => $tally[$rule->uuid] ?? 0, 'capped' => $scan['capped']];
            }

            return ['counts' => $counts, 'scanned' => $scan['scanned'], 'capped' => $scan['capped']];
        });
    }
}
