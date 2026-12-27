<?php

namespace App\Domain\Insights;

use App\Domain\Leads\LeadCounters;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\User;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;

/**
 * "Who is about to be lost", from facts the workspace already holds: a first reply that is late, a customer who wrote
 * last and has no answer, a follow-up that is overdue, a stage that has not moved, a visit nobody came to.
 *
 * Computed inside the system only. Nothing here is sent to a model, nothing here sends or changes anything: a signal
 * says what it saw and where the list is; acting on it is a recommended action a person approves (docs/LOSS_RISK.md).
 *
 * Every signal is {kind, reason, evidence{count, open}, sample, confidence, link, action, automatic:false}. The count is
 * the length of the list `link` opens (LeadCounters through the lead list's `view`, or the visits list). A rule with
 * nothing to show is absent from the answer, never a zero; with no open leads at all there is no confidence to state.
 */
final class LossRisk
{
    /** kind => [LeadCounters key behind it, the recommended action (a proposal, never executed here)] */
    public const LEAD_SIGNALS = [
        'first_reply_late' => ['awaiting_contact', 'call_now'],
        'customer_waiting' => ['reply_waiting', 'reply_now'],
        'follow_up_overdue' => ['overdue', 'call_now'],
        'stage_stalled' => ['stalled', 'review_stage'],
        'no_answer_48h' => ['no_reply_48h', 'try_another_channel'],
    ];

    public const VISIT_DAYS = 14;

    /** @return list<array<string,mixed>> */
    public function detect(?User $viewer = null, ?CarbonImmutable $today = null): array
    {
        $tz = LeadCounters::timezoneFor($viewer);
        $target = LeadCounters::targetFor($viewer);
        $uid = (int) ($viewer?->id ?? 0);
        $open = LeadCounters::apply(Lead::query(), 'open', $tz, $target, $uid)->count();
        $out = [];

        if ($open > 0) {
            foreach (self::LEAD_SIGNALS as $kind => [$key, $action]) {
                $count = LeadCounters::apply(Lead::query(), $key, $tz, $target, $uid)->count();

                if ($count > 0) {
                    $out[] = $this->signal($kind, $count, $open, '/leads?view='.$key, $action);
                }
            }
        }

        $today ??= WorkspaceDay::today();
        $from = $today->subDays(self::VISIT_DAYS)->toDateString();
        $to = $today->toDateString();
        $missed = Appointment::query()->where('status', Appointment::NO_SHOW)
            ->where('scheduled_at', '>=', $today->subDays(self::VISIT_DAYS)->startOfDay())->where('scheduled_at', '<=', $today->endOfDay())->count();

        if ($missed > 0) {
            $out[] = $this->signal('visit_missed', $missed, $open, "/appointments?status=no_show&from={$from}&to={$to}", 'rebook_visit');
        }

        return $out;
    }

    /**
     * The signals that apply to one lead, by the very predicates behind the counts: a lead is in a signal's count
     * if and only if it is in the signal's list.
     *
     * @return list<string> kinds
     */
    public function forLead(Lead $lead, ?User $viewer = null): array
    {
        $tz = LeadCounters::timezoneFor($viewer);
        $target = LeadCounters::targetFor($viewer);
        $uid = (int) ($viewer?->id ?? 0);
        $kinds = [];

        foreach (self::LEAD_SIGNALS as $kind => [$key]) {
            if (LeadCounters::apply(Lead::query()->whereKey($lead->id), $key, $tz, $target, $uid)->exists()) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    public static function confidence(int $open): string
    {
        return $open >= 50 ? 'high' : ($open >= 15 ? 'medium' : 'low');
    }

    /** @return array<string,mixed> */
    private function signal(string $kind, int $count, int $open, string $link, string $action): array
    {
        return [
            'kind' => $kind,
            'reason' => $kind,
            'evidence' => ['count' => $count, 'open' => $open],
            'sample' => $open,
            'confidence' => $open > 0 ? self::confidence($open) : null,
            'link' => $link,
            'action' => $action,
            'automatic' => false,
        ];
    }
}
