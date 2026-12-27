<?php

namespace App\Domain\Actions;

use App\Domain\Leads\LeadCounters;
use App\Models\ActionProposal;
use App\Models\Lead;
use App\Models\ProposalOutcome;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;

/**
 * What a carried-out proposal did, read from the leads of its campaign and nothing else: how many came and how many
 * qualified (by LeadCounters' own rule) in the days before it ran and in the same number of days after it. No spend,
 * no customer field; the counts are computed here and never sent to a model.
 *
 * A reading that has not been taken is NULL (a dash), never zero. The proposal's campaign list with the same dates
 * opens exactly the rows counted. A before/after difference is not a cause: it is shown as two readings.
 */
final class ProposalOutcomes
{
    public const DEFAULT_WINDOW = 7;

    public static function windowDays(): int
    {
        return max(1, min(30, (int) config('platform.proposal_outcome_window_days', self::DEFAULT_WINDOW)));
    }

    /** Called when a proposal has been carried out: freezes the "before" and fixes when to read the "after". */
    public function snapshot(ActionProposal $p, ?int $window = null): ?ProposalOutcome
    {
        if ($p->campaign_id === null || $p->executed_at === null) {
            return null;
        }

        $w = max(1, min(30, $window ?? self::windowDays()));
        $day = CarbonImmutable::parse($p->executed_at)->startOfDay();
        $before = [$day->subDays($w)->toDateString(), $day->subDay()->toDateString()];
        $after = [$day->toDateString(), $day->addDays($w - 1)->toDateString()];
        [$leads, $qualified] = $this->count((int) $p->campaign_id, $before[0], $before[1]);

        return ProposalOutcome::query()->firstOrCreate(['action_proposal_id' => $p->id], [
            'campaign_id' => $p->campaign_id, 'status' => $p->status, 'window_days' => $w,
            'before_from' => $before[0], 'before_to' => $before[1], 'before_leads' => $leads, 'before_qualified' => $qualified,
            'after_from' => $after[0], 'after_to' => $after[1], 'measure_at' => $day->addDays($w),
        ]);
    }

    /** Reads the "after" of every outcome whose window is complete. Returns how many were read. */
    public function measureDue(): int
    {
        $done = 0;

        ProposalOutcome::query()->whereNull('measured_at')->where('measure_at', '<=', now())->orderBy('id')->limit(500)->get()->each(function (ProposalOutcome $o) use (&$done) {
            [$leads, $qualified] = $this->count((int) $o->campaign_id, $o->after_from->toDateString(), $o->after_to->toDateString());
            $o->update(['after_leads' => $leads, 'after_qualified' => $qualified, 'measured_at' => now()]);
            $done++;
        });

        return $done;
    }

    /** @return array{state:string,window_days:int,before:array{leads:int,qualified:int},after:?array{leads:int,qualified:int},leads_change:?int,qualified_change:?int,links:array<string,?string>}|null */
    public static function present(ActionProposal $p): ?array
    {
        $o = $p->loadMissing('outcome')->outcome;

        if ($o === null) {
            return null;
        }

        $measured = $o->measured_at !== null;
        $ref = $p->campaign?->uuid;
        $link = fn (string $from, string $to, ?string $view = null) => $ref ? '/leads?campaign_ref='.$ref.'&date_from='.$from.'&date_to='.$to.($view ? '&cohort='.$view : '') : null;
        $b = [$o->before_from->toDateString(), $o->before_to->toDateString()];
        $a = [$o->after_from->toDateString(), $o->after_to->toDateString()];

        return [
            'state' => $measured ? 'measured' : 'waiting',
            'window_days' => (int) $o->window_days,
            'before' => ['leads' => (int) $o->before_leads, 'qualified' => (int) $o->before_qualified],
            'after' => $measured ? ['leads' => (int) $o->after_leads, 'qualified' => (int) $o->after_qualified] : null,
            'leads_change' => $measured ? (int) $o->after_leads - (int) $o->before_leads : null,
            'qualified_change' => $measured ? (int) $o->after_qualified - (int) $o->before_qualified : null,
            'links' => [
                'before_leads' => $link($b[0], $b[1]), 'before_qualified' => $link($b[0], $b[1], 'qualified'),
                'after_leads' => $measured ? $link($a[0], $a[1]) : null, 'after_qualified' => $measured ? $link($a[0], $a[1], 'qualified') : null,
            ],
        ];
    }

    /** @return array{0:int,1:int} leads created on the given days (inclusive) and how many of them are qualified by LeadCounters' rule */
    private function count(int $campaignId, string $from, string $to): array
    {
        $q = Lead::query()->where('campaign_ref_id', $campaignId)->where('leads.created_at', '>=', WorkspaceDay::startOf($from))->where('leads.created_at', '<=', WorkspaceDay::endOf($to));
        $t = LeadCounters::tally($q, ['cohort_qualified']);

        return [$t['total'], $t['cohort_qualified']];
    }
}
