<?php

namespace App\Domain\Repairs;

use App\Domain\Leads\LeadCounters;
use App\Enums\ActivityType;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Where a number and the list behind it can disagree because of what is stored, not because of the rule.
 *
 * The rules in `LeadCounters` are one SQL fragment used by both the count and the list, so they cannot drift apart. What
 * can is a lead whose stored fields make a rule skip it: handed to a person by automation (`automation_state` =
 * handed_off) with no hand-off moment, so "needs a person" never counts it while the automation list does. The moment
 * comes from the timeline's own hand-off entry; with no entry there is nothing to repair and the lead is only reported.
 *
 * `meta()` also runs the parity probe: every named rule counted once as a tally and once as the list's own filter. A
 * difference there is a code defect, shown as such and never "fixed" by writing data.
 */
class CounterRepair extends RepairKind
{
    public function key(): string
    {
        return 'counts';
    }

    private function candidates()
    {
        return Lead::query()->reorder()->where('automation_state', 'handed_off')->whereNull('handed_off_at');
    }

    public function scan(?string $cursor, int $limit): array
    {
        $leads = $this->candidates()->where('id', '>', (int) $cursor)->orderBy('id')->limit($limit)->get();

        return [
            'items' => array_values(array_filter($leads->map(fn (Lead $l) => $this->proposal($l))->all())),
            'next' => $leads->count() === $limit ? (string) $leads->last()->id : null,
        ];
    }

    public function find(string $key): ?Proposal
    {
        $lead = $this->candidates()->where('uuid', $key)->first();

        return $lead ? $this->proposal($lead) : null;
    }

    private function proposal(Lead $lead): Proposal
    {
        $moment = DB::table('lead_activities')->where('lead_id', $lead->id)->where('type', ActivityType::HandedOff->value)->max('created_at');
        $edits = $moment ? [['table' => 'leads', 'id' => $lead->id, 'field' => 'handed_off_at', 'before' => null, 'after' => Edits::time($moment)]] : [];

        return new Proposal('counts', $lead->uuid, (string) $lead->full_name, $edits, $edits !== [], $moment ? 'timeline_handoff' : 'needs_person', ['rule' => 'needs_human']);
    }

    public function meta(?User $viewer): array
    {
        $timezone = LeadCounters::timezoneFor($viewer);
        $target = LeadCounters::targetFor($viewer);
        $tally = LeadCounters::tally(Lead::query(), LeadCounters::KEYS, $timezone, $target);
        $differ = [];

        foreach (LeadCounters::KEYS as $key) {
            $list = LeadCounters::apply(Lead::query()->reorder(), $key, $timezone, $target)->count();

            if ($list !== $tally[$key]) {
                $differ[] = ['rule' => $key, 'count' => $tally[$key], 'list' => $list];
            }
        }

        return ['parity' => ['checked' => count(LeadCounters::KEYS), 'differ' => $differ]];
    }
}
