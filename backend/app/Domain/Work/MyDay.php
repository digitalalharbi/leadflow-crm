<?php

namespace App\Domain\Work;

use App\Domain\Leads\InterestSla;
use App\Domain\Leads\LeadCounters;
use App\Domain\Sequences\SequenceMessage;
use App\Domain\Sla\FirstContactDeadline;
use App\Domain\Sla\LateLeads;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\ContactSequenceRun;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * One person's day as one ordered queue, and the same day for a whole team.
 *
 * Five kinds of work, each defined once by {@see LeadCounters} (or by the visit calendar), so a number on a chip
 * and the rows behind it are the same predicate:
 *
 *   first_contact  a new lead nobody has contacted yet, with the workspace's first-contact clock running
 *   reply          the customer wrote last and nobody answered
 *   appointment    a visit on today's calendar
 *   overdue        a promised follow-up whose time has passed
 *   today          a follow-up due before the day ends
 *
 * A lead is one row however many kinds it falls under: it takes the most urgent kind and lists the others.
 * Only leads assigned to the person appear on their own day (a manager's own day is their own leads too);
 * the team view is the one that looks across people, and only for those who see every lead.
 *
 * Everything is read under the tenant scope of the models, so another workspace's lead, follow-up or visit is
 * never reachable from here.
 */
final class MyDay
{
    /**
     * Every list the queue has a chip for, in the order the chips are shown.
     *
     * `sla_breached` is a TAG, not a place a lead lives: a lead past its first-contact target is still a first
     * contact (its row says so), and the chip is how the late ones are pulled out of that pile.
     */
    public const KINDS = ['sla_breached', 'first_contact', 'reply', 'ready', 'appointment', 'overdue', 'today', 'unassigned'];

    /**
     * The kinds a lead's row can BE, most urgent first. A lead on several takes the first of these it carries.
     * A visit comes before `ready`: booking one makes the lead visit-ready (InterestEngine), so the other way round
     * no row could ever say "visit".
     */
    public const PRIMARY = ['first_contact', 'reply', 'appointment', 'ready', 'overdue', 'today', 'unassigned'];

    /** Rows read per kind. The counts are exact; `truncated` says when a list is shorter than its count. */
    private const CAP = 100;

    /**
     * One person's queue.
     *
     * `$filters` narrows every list the same way: `project` (a project's uuid), `priority` (priority leads only) and,
     * for those who see every lead, `owner` (another person's day). A project or owner that is not in this workspace
     * is an empty day, never the whole one.
     *
     * @param  array{project?:?string,priority?:?bool,owner?:?string}  $filters
     * @return array<string,mixed>
     */
    public function board(User $user, array $filters = []): array
    {
        $timezone = LeadCounters::timezoneFor($user);
        $target = LeadCounters::targetFor($user);
        $now = now();

        $subject = $user;
        $empty = false;

        if (! empty($filters['owner']) && $user->seesAllLeads()) {
            $subject = User::query()->inWorkspace()->where('uuid', $filters['owner'])->first();
            $empty = $subject === null;
        }

        $projectId = ! empty($filters['project']) ? Project::query()->where('uuid', $filters['project'])->value('id') : null;
        $empty = $empty || (! empty($filters['project']) && $projectId === null);
        $priority = ! empty($filters['priority']);

        $narrow = fn (Builder $q): Builder => $q
            ->with('project:id,uuid,name')
            ->when($projectId, fn (Builder $b) => $b->where('leads.project_id', $projectId))
            ->when($priority, fn (Builder $b) => $b->where('leads.is_priority', true))
            ->when($empty, fn (Builder $b) => $b->whereRaw('false'));

        $mine = fn (): Builder => $narrow(Lead::query()->reorder()->where('leads.assigned_to', $subject?->id ?? 0));
        $rule = fn (string $key): Builder => LeadCounters::apply($mine(), $key, $timezone, $target);

        // Late is the lead's OWN first-contact deadline (FirstContactDeadline in working minutes), the same one the team board reads.
        $settings = $user->tenant?->settings;
        $breached = array_keys(LateLeads::breached($mine(), $settings, $now));

        $sets = [
            'sla_breached' => $mine()->whereRaw(LateLeads::sqlIn($breached)),
            'first_contact' => $rule('uncontacted')->where('leads.status', 'new'),
            'reply' => $rule('reply_waiting'),
            'ready' => $rule('ready'),
            'overdue' => $rule('overdue'),
            'today' => $rule('due_later_today'),
            // Nobody's yet: the leads a person may take. Never external windows (they work no leads).
            'unassigned' => $user->isExternal()
                ? $narrow(Lead::query()->reorder())->whereRaw('false')
                : LeadCounters::apply($narrow(Lead::query()->reorder()), 'unassigned', $timezone, $target)->where('leads.status', 'new'),
        ];

        $appointments = $empty || $subject === null ? collect()->groupBy('lead_id') : $this->upcomingVisits($subject, $timezone)->get()->groupBy('lead_id');

        /** @var array<int,array<string,mixed>> $rows keyed by lead id */
        $rows = [];
        $counts = array_fill_keys(self::KINDS, 0);
        $truncated = false;

        foreach ($sets as $kind => $query) {
            $total = (clone $query)->count();
            $counts[$kind] = $total;
            $truncated = $truncated || $total > self::CAP;

            foreach ($query->with('project:id,name,automation_settings,scoring')->orderBy('leads.created_at')->limit(self::CAP)->get() as $lead) {
                $rows[$lead->id] ??= ['lead' => $lead, 'kinds' => []];
                $rows[$lead->id]['kinds'][] = $kind;
            }
        }

        // A visit is a lead with a time on the calendar; the lead may not be in any set above.
        $visitLeads = Lead::query()->reorder()->with('project:id,uuid,name')->whereIn('leads.id', $appointments->keys())
            ->when($projectId, fn (Builder $b) => $b->where('leads.project_id', $projectId))
            ->when($priority, fn (Builder $b) => $b->where('leads.is_priority', true))
            ->whereRaw(LeadCounters::rule('open', $timezone, $target))->get()->keyBy('id');

        foreach ($appointments as $leadId => $visits) {
            if (! isset($visitLeads[$leadId])) {
                continue;
            }

            $counts['appointment']++;
            $rows[$leadId] ??= ['lead' => $visitLeads[$leadId], 'kinds' => []];
            $rows[$leadId]['kinds'][] = 'appointment';
            $rows[$leadId]['appointment'] = $visits->sortBy('scheduled_at')->first();
        }

        $followUps = FollowUp::query()->pending()
            ->whereIn('lead_id', array_keys($rows))
            ->orderBy('due_at')->get()->groupBy('lead_id')->map->first();

        // The WhatsApp wording each lead's running contact sequence offers: one query for all of them.
        $runs = ContactSequenceRun::query()->where('status', ContactSequenceRun::ACTIVE)->whereIn('lead_id', array_keys($rows))
            ->with('sequence')->get()->keyBy('lead_id');
        $company = $user->tenant?->branding?->company_name ?: $user->tenant?->name;

        $canClaim = ! $user->isExternal();

        $items = collect($rows)
            ->map(fn (array $row) => $this->item($row, $followUps[$row['lead']->id] ?? null, $target, $now, $canClaim && $user->reaches($row['lead']->project_id), $settings, $runs[$row['lead']->id] ?? null, $user, $company))
            ->sortBy(fn (array $item) => [array_search($item['kind'], self::PRIMARY, true), $item['order_at']])
            ->values()
            ->map(fn (array $item) => collect($item)->except('order_at')->all())
            ->all();

        return [
            'items' => $items,
            // Chips and the list agree: a kind's count is the leads that carry that kind.
            'counts' => $counts + ['total' => count($items)],
            'truncated' => $truncated,
            'snooze' => $this->snoozePresets($now, $timezone),
            'filters' => ['project' => $filters['project'] ?? null, 'priority' => $priority, 'owner' => $subject?->id !== $user->id ? ($filters['owner'] ?? null) : null],
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * The customers who cost the most if they wait one more day, worked out over EVERY lead the person may see (a rep:
     * the leads assigned to them; a manager: the whole workspace), not over the rows a screen happened to load.
     *
     * "Late" is the one definition the leads list's `late=1` and the team board read: a promised follow-up that passed,
     * or a first contact past the lead's own deadline ({@see LateLeads}). They are ordered by what costs most:
     *
     *   1. a first contact past its deadline
     *   2. the oldest broken promise
     *   3. hot before not hot, a flagged (priority) lead before an unflagged one, then the one that has waited longest
     *
     * `total` is the number of leads the late list opens, whatever `limit` is, so a card that says "12" is 12 on the list.
     *
     * @return array{items:list<array<string,mixed>>,total:int,breached:int,generated_at:string}
     */
    public function risk(User $user, int $limit = 5): array
    {
        $timezone = LeadCounters::timezoneFor($user);
        $target = LeadCounters::targetFor($user);
        $settings = $user->tenant?->settings;
        $now = now();

        $scope = fn (): Builder => Lead::query()->reorder()->visibleTo($user);
        $ids = array_keys(LateLeads::breached($scope(), $settings, $now));
        $isBreached = LateLeads::sqlIn($ids);

        $late = $scope()->whereRaw('('.LeadCounters::rule('overdue', $timezone, $target).' or ('.LeadCounters::rule('open').' and '.$isBreached.'))');
        $total = (clone $late)->count();

        $leads = $late
            ->with('project:id,uuid,name')
            ->orderByRaw("case when {$isBreached} then 0 else 1 end")
            ->orderByRaw('leads.next_follow_up_at asc nulls last')
            ->orderByRaw("case when leads.temperature = 'hot' then 0 else 1 end")
            ->orderByRaw('case when leads.is_priority then 0 else 1 end')
            ->orderBy('leads.created_at')
            ->orderBy('leads.id')
            ->limit(max(1, min($limit, 20)))
            ->get();

        $flagged = array_flip($ids);

        return [
            'items' => $leads->map(fn (Lead $lead) => [
                'id' => $lead->uuid,
                'name' => $lead->full_name,
                'phone' => $lead->phone,
                'whatsapp' => $lead->phone_normalized ? ltrim($lead->phone_normalized, '+') : null,
                'project' => $lead->project ? ['id' => $lead->project->uuid, 'name' => $lead->project->name] : null,
                'status' => $lead->status?->value,
                'temperature' => $lead->temperature?->value,
                'priority' => (bool) $lead->is_priority,
                'breached' => isset($flagged[$lead->id]),
                'due_at' => $lead->next_follow_up_at?->toIso8601String(),
                'assigned_to' => $lead->assigned_to,
            ])->map(fn (array $row) => collect($row)->except('assigned_to')->all())->all(),
            'total' => $total,
            'breached' => count($ids),
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * The team's queue health, one row per person who owns leads: how many are late, how many were never
     * touched, and how many customers are waiting for an answer. Each number links to the list it counts.
     *
     * @return array<string,mixed>
     */
    public function team(User $viewer): array
    {
        $timezone = LeadCounters::timezoneFor($viewer);
        $target = LeadCounters::targetFor($viewer);
        $sql = LeadCounters::sql($timezone, $target);

        // The same late as «يومي»: each lead's own first-contact deadline, not a flat workspace number.
        $breached = LateLeads::breached(Lead::query()->whereNotNull('leads.assigned_to')->whereRaw($sql['open']), $viewer->tenant?->settings);
        $late = LateLeads::sqlIn(array_keys($breached));
        $breachedBy = array_count_values(array_filter($breached, fn ($owner) => $owner !== null));

        $rows = Lead::query()->reorder()
            ->whereNotNull('leads.assigned_to')
            ->whereRaw($sql['open'])
            ->selectRaw("leads.assigned_to,
                count(*) as open,
                count(*) filter (where {$sql['overdue']} or {$late}) as late,
                count(*) filter (where {$sql['uncontacted']}) as no_touch,
                count(*) filter (where {$sql['reply_waiting']}) as waiting,
                count(*) filter (where {$sql['due_later_today']}) as due_later_today")
            ->groupBy('leads.assigned_to')->get();

        $people = User::query()->whereIn('id', $rows->pluck('assigned_to'))->where('is_active', true)
            ->get(['id', 'uuid', 'name', 'role'])->keyBy('id');

        $reps = $rows->filter(fn ($r) => isset($people[$r->assigned_to]))->map(function ($r) use ($people, $breachedBy) {
            $late = (int) $r->late;
            $noTouch = (int) $r->no_touch;
            $waiting = (int) $r->waiting;

            return [
                'id' => $people[$r->assigned_to]->uuid,
                'name' => $people[$r->assigned_to]->name,
                'open' => (int) $r->open,
                'late' => $late,
                'breached' => $breachedBy[(int) $r->assigned_to] ?? 0,
                'no_touch' => $noTouch,
                'waiting' => $waiting,
                'due_later_today' => (int) $r->due_later_today,
                // How much of this person's queue is on fire: the share of open leads that are late or waiting on a person.
                'health' => $this->health((int) $r->open, $late, $noTouch, $waiting),
            ];
        })->sortBy([['late', 'desc'], ['waiting', 'desc'], ['no_touch', 'desc']])->values();

        return [
            'reps' => $reps->all(),
            // The people who own nothing open: a manager sees who is free to take more, not only who is drowning.
            'idle' => User::query()->where('is_active', true)->where('role', Role::Sales)
                ->whereNotIn('id', $rows->pluck('assigned_to'))->count(),
            'unassigned' => Lead::query()->reorder()->whereRaw($sql['unassigned'])->count(),
            'totals' => [
                'open' => (int) $reps->sum('open'), 'late' => (int) $reps->sum('late'), 'breached' => (int) $reps->sum('breached'),
                'no_touch' => (int) $reps->sum('no_touch'), 'waiting' => (int) $reps->sum('waiting'),
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** 'ok' | 'watch' | 'late': a colour for the row, from the numbers beside it. */
    private function health(int $open, int $late, int $noTouch, int $waiting): string
    {
        if ($open === 0) {
            return 'ok';
        }

        $share = ($late + $waiting) / $open;

        return match (true) {
            $late > 0 && $share >= 0.3 => 'late',
            $late > 0 || $waiting > 0 || $noTouch > 0 => 'watch',
            default => 'ok',
        };
    }

    /**
     * Visits from the start of today to the end of tomorrow, in the workspace's own days: what a person prepares for,
     * not only what is on in the next hours.
     *
     * @return Builder<Appointment>
     */
    private function upcomingVisits(User $user, string $timezone): Builder
    {
        $from = now()->setTimezone($timezone)->startOfDay()->utc();
        $to = now()->setTimezone($timezone)->addDay()->endOfDay()->utc();

        return Appointment::query()
            ->whereIn('status', Appointment::BOOKED)
            ->whereBetween('scheduled_at', [$from, $to])
            ->where(fn (Builder $q) => $q->where('appointments.assigned_to', $user->id)
                ->orWhereHas('lead', fn (Builder $l) => $l->where('leads.assigned_to', $user->id)));
    }

    /**
     * @param  array{lead:Lead,kinds:list<string>,appointment?:Appointment}  $row
     * @return array<string,mixed>
     */
    private function item(array $row, ?FollowUp $followUp, int $target, CarbonInterface $now, bool $canClaim = false, $settings = null, ?ContactSequenceRun $run = null, ?User $user = null, ?string $company = null): array
    {
        /** @var Lead $lead */
        $lead = $row['lead'];
        $kinds = collect(self::KINDS)->filter(fn (string $k) => in_array($k, $row['kinds'], true))->values();
        $kind = collect(self::PRIMARY)->first(fn (string $k) => in_array($k, $row['kinds'], true));
        $visit = $row['appointment'] ?? null;

        // The clock the person is racing: the first-contact target, or the interest window of a customer who is waiting.
        $sla = null;

        $first = FirstContactDeadline::for($lead, $settings, Carbon::instance($now));

        if ($first !== null) {
            $sla = ['kind' => 'first_contact', 'deadline' => $first['deadline']->toIso8601String(), 'minutes_left' => $first['minutes_left'],
                'state' => $first['state'], 'target_minutes' => $first['target_minutes'], 'basis' => $first['basis']];
        } elseif ($interest = InterestSla::for($lead, $now)) {
            $sla = ['kind' => 'interest', 'deadline' => $interest['deadline'], 'minutes_left' => $interest['minutes_left'], 'state' => $interest['state']];
        }

        $orderAt = match ($kind) {
            'first_contact', 'unassigned' => $lead->created_at,
            'ready' => $lead->interest_at ?? $lead->created_at,
            'reply' => $lead->last_customer_message_at ?? $lead->created_at,
            'appointment' => $visit?->scheduled_at ?? $now,
            default => $followUp?->due_at ?? $lead->next_follow_up_at ?? $now,
        };

        return [
            'id' => $lead->uuid,
            'name' => $lead->full_name,
            'phone' => $lead->phone,
            'whatsapp' => $lead->phone_normalized ? ltrim($lead->phone_normalized, '+') : null,
            'city' => $lead->city,
            'project' => $lead->project ? ['id' => $lead->project->uuid, 'name' => $lead->project->name] : null,
            'priority' => (bool) $lead->is_priority,
            'unassigned_reason' => $kind === 'unassigned' ? $lead->unassigned_reason : null,
            'can_claim' => $kind === 'unassigned' && $canClaim,
            'status' => $lead->status?->value,
            'temperature' => $lead->temperature?->value,
            'kind' => $kind,
            'kinds' => $kinds->all(),
            'sla' => $sla,
            // Words for the attempt the running sequence is on; null when no sequence runs or the customer opted out.
            'message' => $run?->sequence ? $this->message($run, $lead, $user, $company) : null,
            'waiting_since' => $lead->last_customer_message_at?->toIso8601String(),
            'due_at' => ($kind === 'appointment' ? $visit?->scheduled_at : ($followUp?->due_at ?? $lead->next_follow_up_at))?->toIso8601String(),
            'follow_up_id' => $followUp?->uuid,
            'appointment_at' => $visit?->scheduled_at?->toIso8601String(),
            'order_at' => $orderAt->getTimestamp(),
        ];
    }

    /** @return ?array{text:string, footer:string, full:string, attempt:int} */
    private function message(ContactSequenceRun $run, Lead $lead, ?User $user, ?string $company): ?array
    {
        $message = SequenceMessage::for($run->sequence, $lead, $user?->name, $company, $run->attempts + 1);

        return $message['full'] === null ? null : ['text' => $message['text'], 'footer' => $message['footer'], 'full' => $message['full'], 'attempt' => $run->attempts + 1];
    }

    /**
     * The three ways to put a follow-up off, worked out in the workspace's own clock so the phone's timezone
     * never decides when "tonight" is.
     *
     * @return array{hour:string,tonight:string,tomorrow:string}
     */
    private function snoozePresets(CarbonInterface $now, string $timezone): array
    {
        $local = $now->copy()->setTimezone($timezone);
        $tonight = $local->hour < 19 ? $local->copy()->setTime(20, 0) : $local->copy()->addHours(2);

        return [
            'hour' => $now->copy()->addHour()->toIso8601String(),
            'tonight' => $tonight->utc()->toIso8601String(),
            'tomorrow' => $local->copy()->addDay()->setTime(9, 0)->utc()->toIso8601String(),
        ];
    }
}
