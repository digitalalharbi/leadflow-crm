<?php

namespace App\Domain\Work;

use App\Domain\Leads\InterestSla;
use App\Domain\Leads\LeadCounters;
use App\Domain\Sequences\SequenceMessage;
use App\Domain\Sla\FirstContactDeadline;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\ContactSequenceRun;
use App\Models\FollowUp;
use App\Models\Lead;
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
    /** Most urgent first. The order the queue is worked in. */
    public const KINDS = ['first_contact', 'reply', 'appointment', 'overdue', 'today'];

    /** Rows read per kind. The counts are exact; `truncated` says when a list is shorter than its count. */
    private const CAP = 100;

    /** @return array<string,mixed> */
    public function board(User $user): array
    {
        $timezone = LeadCounters::timezoneFor($user);
        $target = LeadCounters::targetFor($user);
        $now = now();

        $mine = fn (): Builder => Lead::query()->reorder()->where('leads.assigned_to', $user->id);
        $rule = fn (string $key): Builder => LeadCounters::apply($mine(), $key, $timezone, $target);

        $sets = [
            'first_contact' => $rule('uncontacted')->where('leads.status', 'new'),
            'reply' => $rule('reply_waiting'),
            'overdue' => $rule('overdue'),
            'today' => $rule('due_later_today'),
        ];

        $appointments = $this->todaysVisits($user, $timezone)->get()->groupBy('lead_id');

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
        $visitLeads = Lead::query()->reorder()->whereIn('leads.id', $appointments->keys())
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
        $settings = $user->tenant?->settings;
        $company = $user->tenant?->branding?->company_name ?: $user->tenant?->name;

        $items = collect($rows)
            ->map(fn (array $row) => $this->item($row, $followUps[$row['lead']->id] ?? null, $target, $now, $settings, $runs[$row['lead']->id] ?? null, $user, $company))
            ->sortBy(fn (array $item) => [array_search($item['kind'], self::KINDS, true), $item['order_at']])
            ->values()
            ->map(fn (array $item) => collect($item)->except('order_at')->all())
            ->all();

        return [
            'items' => $items,
            // Chips and the list agree: a kind's count is the leads that carry that kind.
            'counts' => $counts + ['total' => count($items)],
            'truncated' => $truncated,
            'snooze' => $this->snoozePresets($now, $timezone),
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

        $rows = Lead::query()->reorder()
            ->whereNotNull('leads.assigned_to')
            ->whereRaw($sql['open'])
            ->selectRaw("leads.assigned_to,
                count(*) as open,
                count(*) filter (where {$sql['overdue']} or {$sql['awaiting_contact']}) as late,
                count(*) filter (where {$sql['uncontacted']}) as no_touch,
                count(*) filter (where {$sql['reply_waiting']}) as waiting,
                count(*) filter (where {$sql['due_later_today']}) as due_later_today")
            ->groupBy('leads.assigned_to')->get();

        $people = User::query()->whereIn('id', $rows->pluck('assigned_to'))->where('is_active', true)
            ->get(['id', 'uuid', 'name', 'role'])->keyBy('id');

        $reps = $rows->filter(fn ($r) => isset($people[$r->assigned_to]))->map(function ($r) use ($people) {
            $late = (int) $r->late;
            $noTouch = (int) $r->no_touch;
            $waiting = (int) $r->waiting;

            return [
                'id' => $people[$r->assigned_to]->uuid,
                'name' => $people[$r->assigned_to]->name,
                'open' => (int) $r->open,
                'late' => $late,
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
                'open' => (int) $reps->sum('open'), 'late' => (int) $reps->sum('late'),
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

    /** @return Builder<Appointment> */
    private function todaysVisits(User $user, string $timezone): Builder
    {
        $from = now()->setTimezone($timezone)->startOfDay()->utc();
        $to = now()->setTimezone($timezone)->endOfDay()->utc();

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
    private function item(array $row, ?FollowUp $followUp, int $target, CarbonInterface $now, $settings = null, ?ContactSequenceRun $run = null, ?User $user = null, ?string $company = null): array
    {
        /** @var Lead $lead */
        $lead = $row['lead'];
        $kinds = collect(self::KINDS)->filter(fn (string $k) => in_array($k, $row['kinds'], true))->values();
        $kind = $kinds->first();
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
            'first_contact' => $lead->created_at,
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

    /** @return ?array{text:string, footer:string, full:string} */
    private function message(ContactSequenceRun $run, Lead $lead, ?User $user, ?string $company): ?array
    {
        $message = SequenceMessage::for($run->sequence, $lead, $user?->name, $company);

        return $message['full'] === null ? null : ['text' => $message['text'], 'footer' => $message['footer'], 'full' => $message['full']];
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
