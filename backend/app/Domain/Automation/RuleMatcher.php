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
 * The scan is bounded (newest first): past the bound the answer says "at least" (`capped`) instead of
 * pretending to be exact.
 */
class RuleMatcher
{
    public const SCAN_LIMIT = 1000;

    public function __construct(private ConditionEvaluator $evaluator) {}

    /** @return Builder<Lead> */
    public function pool(User $user): Builder
    {
        return Lead::query()->visibleTo($user)->whereRaw(LeadCounters::rule('open'));
    }

    /**
     * @param  array<int,array<string,mixed>>  $conditions
     * @return array{count:int, scanned:int, capped:bool, ids:list<int>, examples:list<array{id:string,full_name:string,status:?string}>}
     */
    public function run(array $conditions, string $match, User $user, int $examples = 5): array
    {
        $leads = $this->pool($user)->latest('leads.id')->limit(self::SCAN_LIMIT + 1)->get();
        $capped = $leads->count() > self::SCAN_LIMIT;
        $leads = $leads->take(self::SCAN_LIMIT);

        $matched = $leads->filter(fn (Lead $lead) => $this->evaluator->evaluate($lead, $conditions, [], $match)['matched'])->values();

        return [
            'count' => $matched->count(),
            'scanned' => $leads->count(),
            'capped' => $capped,
            'ids' => $matched->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'examples' => $matched->take($examples)->map(fn (Lead $lead) => [
                'id' => $lead->uuid, 'full_name' => $lead->full_name, 'status' => $lead->status?->value,
            ])->all(),
        ];
    }

    /** @return array{count:int, scanned:int, capped:bool, ids:list<int>, examples:list<array{id:string,full_name:string,status:?string}>} */
    public function forRule(AutomationRule $rule, User $user, int $examples = 5): array
    {
        return $this->run((array) ($rule->conditions ?? []), $rule->condition_match ?? ConditionEvaluator::MATCH_ALL, $user, $examples);
    }

    /**
     * Every rule's count for the board, cached for a minute per viewer: a screen of twenty cards must not rescan
     * the leads twenty times, and a count that is a minute old is still a "right now" for a board.
     *
     * @return array{counts:array<string,array{count:int,capped:bool}>, scanned:int, capped:bool}
     */
    public function boardCounts(User $user): array
    {
        $tenant = (int) $user->tenant_id;
        $key = "rule-match-board:{$tenant}:{$user->id}";

        return Cache::remember($key, 60, function () use ($user) {
            $leads = $this->pool($user)->latest('leads.id')->limit(self::SCAN_LIMIT + 1)->get();
            $capped = $leads->count() > self::SCAN_LIMIT;
            $leads = $leads->take(self::SCAN_LIMIT);
            $counts = [];

            foreach (AutomationRule::query()->get() as $rule) {
                $n = $leads->filter(fn (Lead $lead) => $this->evaluator->evaluate($lead, (array) ($rule->conditions ?? []), [], $rule->condition_match ?? ConditionEvaluator::MATCH_ALL)['matched'])->count();
                $counts[$rule->uuid] = ['count' => $n, 'capped' => $capped];
            }

            return ['counts' => $counts, 'scanned' => $leads->count(), 'capped' => $capped];
        });
    }
}
