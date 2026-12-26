<?php

namespace App\Domain\Leads;

use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * How well a team works the leads it is given: the manager's contact-coverage view.
 *
 * Every number is a share of a named whole, and says so: the value, the part, the whole (`denominator`), how many
 * leads it was measured on (`sample`) and, when there is no whole, why the value is absent. A dash is returned
 * for "nothing to measure" and never a zero that looks like "everyone failed"; a real zero stays a zero.
 *
 * THE COHORT. "Eligible" is the leads that ARRIVED in the period (imported history excluded), counted once each
 * however many times they came back, whatever their stage is now. A rule that stamps who acted reads
 * {@see ContactAttempts}; the SQL is LeadCounters' (`attempted`, `reached`, `unattempted`, ...), the same SQL
 * the Leads list takes, so each number opens the rows it counts.
 *
 * The worked example in the spec: 100 leads arrive, a person tries 30 of them and reaches 20. Then
 *   attempt coverage            30%  (30 of 100)
 *   successful contact          20%  (20 of 100: of everything that arrived)
 *   reached of those attempted  67%  (20 of 30: a different question, shown as its own number)
 *   without an attempt          70
 * "Contacted 100%" is never what that says. An automatic message is in none of these.
 *
 * Wall-clock time is used for the speed of the first attempt (arrival to first attempt). The workspace's working
 * hours are not subtracted here: say so in the scope, never silently.
 */
final class ContactMetrics
{
    /** A promised follow-up done within this long of its time counts as kept. */
    public const FOLLOW_UP_GRACE_MINUTES = 60;

    /** @return array<string,mixed> */
    public function build(User $viewer, CarbonInterface $from, CarbonInterface $to, ?string $projectUuid = null, ?string $ownerUuid = null): array
    {
        $timezone = LeadCounters::timezoneFor($viewer);
        $target = LeadCounters::targetFor($viewer);

        $projectId = $projectUuid ? Project::query()->where('uuid', $projectUuid)->value('id') : null;
        $ownerId = $ownerUuid ? User::query()->inWorkspace()->where('uuid', $ownerUuid)->value('id') : null;

        // A project or an owner that does not exist in this workspace is an empty scope, never "everything".
        $unknownScope = ($projectUuid && ! $projectId) || ($ownerUuid && ! $ownerId);

        $eligible = fn (): Builder => Lead::query()->visibleTo($viewer)->reorder()
            ->whereNull('leads.history_imported_at')
            ->where('leads.created_at', '>=', $from->copy()->utc())
            ->where('leads.created_at', '<=', $to->copy()->utc())
            ->when($projectId, fn (Builder $q) => $q->where('leads.project_id', $projectId))
            ->when($ownerId, fn (Builder $q) => $q->where('leads.assigned_to', $ownerId))
            ->when($unknownScope, fn (Builder $q) => $q->whereRaw('false'));

        $keys = ['attempted', 'unattempted', 'reached', 'attempted_in_target', 'cohort_qualified', 'cohort_visit', 'cohort_won', 'cohort_contacted', 'cohort_replied', 'cohort_unanswered'];
        $tally = LeadCounters::tally($eligible(), $keys, $timezone, $target);
        $total = $tally['total'];

        $speed = $this->firstAttemptSpeed($eligible());

        $open = fn (): Builder => Lead::query()->visibleTo($viewer)->reorder()
            ->when($projectId, fn (Builder $q) => $q->where('leads.project_id', $projectId))
            ->when($ownerId, fn (Builder $q) => $q->where('leads.assigned_to', $ownerId))
            ->when($unknownScope, fn (Builder $q) => $q->whereRaw('false'));

        $overdue = (int) LeadCounters::apply($open(), 'overdue', $timezone, $target)->count();

        return [
            'period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'timezone' => $timezone],
            'scope' => [
                'kind' => $viewer->seesAllLeads() ? 'all' : 'own',
                'project' => $projectUuid && $projectId ? $projectUuid : null,
                'owner' => $ownerUuid && $ownerId ? $ownerUuid : null,
                'first_contact_target_minutes' => $target,
                // Said out loud so nobody reads working-hours minutes into a wall-clock number.
                'clock' => 'wall_clock',
            ],
            'eligible' => $total,
            'metrics' => [
                'attempt_coverage' => $this->share($tally['attempted'], $total, 'no_eligible_leads'),
                'successful_contact' => $this->share($tally['reached'], $total, 'no_eligible_leads'),
                'reached_of_attempted' => $this->share($tally['reached'], $tally['attempted'], 'no_attempts'),
                'attempted_in_target' => $this->share($tally['attempted_in_target'], $total, 'no_eligible_leads'),
                'without_attempt' => ['count' => $tally['unattempted'], 'denominator' => $total, 'sample' => $total],
                'first_attempt_minutes' => $speed,
                // Communication quality: of the leads written to, the share that answered in the window, how fast, and who is left waiting.
                'reply_rate' => $this->share($tally['cohort_replied'], $tally['cohort_contacted'], 'no_contacted_leads') + ['window_days' => LeadCounters::REPLY_WINDOW_DAYS],
                'first_reply_minutes' => $this->firstReplySpeed($eligible()),
                'unanswered' => ['count' => $tally['cohort_unanswered'], 'denominator' => $tally['cohort_contacted'], 'sample' => $tally['cohort_contacted']],
                'qualification_rate' => $this->share($tally['cohort_qualified'], $total, 'no_eligible_leads'),
                'visit_rate' => $this->share($tally['cohort_visit'], $total, 'no_eligible_leads'),
                'close_rate' => $this->share($tally['cohort_won'], $total, 'no_eligible_leads'),
                // A stock, not a cohort: what is late right now inside the same scope.
                'overdue' => ['count' => $overdue],
                'follow_up_compliance' => $this->followUpCompliance($viewer, $from, $to, $ownerId, $unknownScope),
            ],
            'by_owner' => $this->byOwner($eligible(), $keys, $timezone, $target),
            'definitions' => ['grace_minutes' => self::FOLLOW_UP_GRACE_MINUTES],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** @return array{value:?float,numerator:int,denominator:int,sample:int,reason:?string} */
    private function share(int $part, int $whole, string $reason): array
    {
        return [
            'value' => LeadCounters::rate($part, $whole),
            'numerator' => $part,
            'denominator' => $whole,
            'sample' => $whole,
            'reason' => $whole > 0 ? null : $reason,
        ];
    }

    /**
     * Median and p90 of "arrival to first attempt", over the leads that were attempted. Leads nobody has tried
     * are NOT in this distribution (their wait is still running): they are the "without an attempt" count beside it.
     *
     * @param  Builder<Lead>  $eligible
     * @return array{median:?float,p90:?float,sample:int,reason:?string}
     */
    private function firstAttemptSpeed(Builder $eligible): array
    {
        $row = (clone $eligible)->whereNotNull('leads.first_attempt_at')
            ->whereRaw('leads.first_attempt_at >= leads.created_at')
            ->selectRaw('count(*) as n,
                percentile_cont(0.5) within group (order by extract(epoch from (leads.first_attempt_at - leads.created_at)) / 60) as median,
                percentile_cont(0.9) within group (order by extract(epoch from (leads.first_attempt_at - leads.created_at)) / 60) as p90')
            ->first();

        $n = (int) ($row->n ?? 0);

        return [
            'median' => $n > 0 ? round((float) $row->median, 1) : null,
            'p90' => $n > 0 ? round((float) $row->p90, 1) : null,
            'sample' => $n,
            'reason' => $n > 0 ? null : 'no_attempts',
        ];
    }

    /**
     * Median and p90 of "our first message to the customer's first answer", over the leads that answered in the window.
     *
     * @param  Builder<Lead>  $eligible
     * @return array{median:?float,p90:?float,sample:int,reason:?string}
     */
    private function firstReplySpeed(Builder $eligible): array
    {
        $row = (clone $eligible)->whereRaw(LeadCounters::rule('cohort_replied'))
            ->selectRaw('count(*) as n,
                percentile_cont(0.5) within group (order by extract(epoch from (leads.first_response_at - leads.first_contact_at)) / 60) as median,
                percentile_cont(0.9) within group (order by extract(epoch from (leads.first_response_at - leads.first_contact_at)) / 60) as p90')
            ->first();
        $n = (int) ($row->n ?? 0);

        return ['median' => $n > 0 ? round((float) $row->median, 1) : null, 'p90' => $n > 0 ? round((float) $row->p90, 1) : null, 'sample' => $n, 'reason' => $n > 0 ? null : 'no_replies'];
    }

    /**
     * Of the follow-ups that came due in the period (and whose time has passed), the share a person did on time.
     * A cancelled step is not a promise that was due: it is out of both numbers.
     *
     * @return array{value:?float,numerator:int,denominator:int,sample:int,reason:?string}
     */
    private function followUpCompliance(User $viewer, CarbonInterface $from, CarbonInterface $to, ?int $ownerId, bool $unknownScope): array
    {
        $grace = (int) self::FOLLOW_UP_GRACE_MINUTES;

        $row = FollowUp::query()->visibleTo($viewer)->reorder()
            ->where('follow_ups.status', '<>', FollowUp::CANCELLED)
            ->where('follow_ups.due_at', '>=', $from->copy()->utc())
            ->where('follow_ups.due_at', '<=', min($to->copy()->utc(), now()->utc()))
            ->when($ownerId, fn (Builder $q) => $q->where('follow_ups.assigned_to', $ownerId))
            ->when($unknownScope, fn (Builder $q) => $q->whereRaw('false'))
            ->selectRaw("count(*) as due,
                count(*) filter (where follow_ups.status = 'completed' and follow_ups.completed_at <= follow_ups.due_at + interval '{$grace} minutes') as kept")
            ->first();

        return $this->share((int) ($row->kept ?? 0), (int) ($row->due ?? 0), 'no_follow_ups_due');
    }

    /**
     * One row per person who owns leads in the cohort (and one for nobody), with the same measures and their own
     * denominators. Rows are ordered by how many leads they hold, so a rep with two leads never outranks a rep
     * with sixty on a rate alone: `sample` is on every row for that reason.
     *
     * @param  Builder<Lead>  $eligible
     * @param  list<string>  $keys
     * @return list<array<string,mixed>>
     */
    private function byOwner(Builder $eligible, array $keys, string $timezone, int $target): array
    {
        $select = ['leads.assigned_to', 'count(*) as total'];
        foreach ($keys as $key) {
            $select[] = 'count(*) filter (where '.LeadCounters::rule($key, $timezone, $target).") as {$key}";
        }

        $rows = (clone $eligible)->selectRaw(implode(', ', $select))->groupBy('leads.assigned_to')->get();

        $people = User::query()->inWorkspace()->whereIn('id', $rows->pluck('assigned_to')->filter())
            ->get(['id', 'uuid', 'name'])->keyBy('id');

        return $rows->map(function ($r) use ($people) {
            $user = $r->assigned_to ? ($people[$r->assigned_to] ?? null) : null;
            $total = (int) $r->total;

            return [
                'owner' => $user ? ['id' => $user->uuid, 'name' => $user->name] : null,
                'leads' => $total,
                'attempted' => $this->share((int) $r->attempted, $total, 'no_eligible_leads'),
                'reached' => $this->share((int) $r->reached, $total, 'no_eligible_leads'),
                'without_attempt' => (int) $r->unattempted,
                'qualification_rate' => $this->share((int) $r->cohort_qualified, $total, 'no_eligible_leads'),
                'visit_rate' => $this->share((int) $r->cohort_visit, $total, 'no_eligible_leads'),
                'close_rate' => $this->share((int) $r->cohort_won, $total, 'no_eligible_leads'),
            ];
        })->sortByDesc('leads')->values()->all();
    }
}
