<?php

namespace App\Domain\Sla;

use App\Domain\Automation\ProjectSettings;
use App\Domain\Notifications\AlertLedger;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Enums\MessageDirection;
use App\Enums\Role;
use App\Events\LeadSignal;
use App\Models\AutomationActionLog;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ImportantNotification;
use App\Notifications\SlaBreachNotification;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadAssignmentService;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Finds leads nobody has contacted and walks them up the escalation ladder.
 *
 * The product's premise is that a lead is never silently ignored, and this is
 * the only part of the system that can notice silence — everything else reacts
 * to something happening.
 *
 * Each rung fires at most once per lead, recorded on the lead rather than
 * inferred from timestamps: a sweep that runs twice, or a clock that moves,
 * must not produce two reminders for one breach.
 */
class SlaSweeper
{
    public function __construct(
        private LeadAssignmentService $assignment,
        private ActivityLogger $activities,
        private TenantContext $context,
    ) {}

    /** @return array{reminded:int, escalated:int, reassigned:int} */
    public function sweep(Tenant $tenant): array
    {
        $settings = $tenant->settings;
        $counts = ['reminded' => 0, 'escalated' => 0, 'reassigned' => 0];

        if (! $settings) {
            return $counts;
        }

        $this->context->set($tenant);

        // Open, owned, and never contacted. A lead nobody owns is a different
        // problem — it already shows as unassigned, and reassigning it here
        // would hide that rather than fix it.
        $candidates = Lead::query()
            ->whereNull('history_imported_at')
            ->whereNull('first_contact_at')
            ->whereNotNull('assigned_to')
            ->whereIn('status', [LeadStatus::New->value, LeadStatus::Contacted->value])
            ->with(['project:id,automation_settings,scoring', 'assignee'])
            // Newest first: a backlog of old ones must not keep a new lead from being looked at.
            ->orderByDesc('created_at')
            ->limit(2000)
            ->get();

        /*
         * Measured in working minutes, not wall-clock ones.
         *
         * A lead arriving at two in the morning used to be reminded at ten
         * past, escalated to the management at half past, and taken off its rep
         * by three — for a call nobody could have made. The rep opened their
         * laptop to a breach they could not have avoided, which is the fastest
         * way to teach a team that the SLA is noise.
         *
         * A workspace that has not said when it works is always open, so this
         * is the same number it has always been until somebody says otherwise.
         */
        // The tenant is the one being swept: say so, rather than let each lead look it up again.
        $candidates->each(fn (Lead $lead) => $lead->setRelation('tenant', $tenant));

        $hours = BusinessHours::for($settings);

        foreach ($candidates as $lead) {
            $age = $hours->minutesBetween($lead->created_at, now());

            // A project with its own first-contact target is held to it: its rungs come
            // earlier, or later, in the same proportion as its target does.
            $workspaceTarget = (int) ($settings->first_contact_target_minutes ?: 30);
            $projectTarget = ProjectSettings::firstContactTarget($lead, $workspaceTarget);
            $age = (int) round($age * $workspaceTarget / max(1, $projectTarget));

            $counts['reassigned'] += $this->maybeReassign($lead, $settings, $age);
            $counts['escalated'] += $this->maybeEscalate($lead, $settings, $age);
            $counts['reminded'] += $this->maybeRemind($lead, $settings, $age);
        }

        return $counts;
    }

    /**
     * Leads nobody owns, left past the first-contact target: the managers are told, once each.
     *
     * Measured in the workspace's working minutes against the project's target, the same clock a rep's lead runs
     * on. The lead keeps showing in the unassigned queue; this is only the rung that makes a person look at it,
     * with the reason distribution could not place it. Returns how many managers' alerts were raised for leads.
     */
    public function escalateUnassigned(Tenant $tenant): int
    {
        $settings = $tenant->settings;

        if (! $settings) {
            return 0;
        }

        $this->context->set($tenant);
        $hours = BusinessHours::for($settings);
        $workspaceTarget = (int) ($settings->first_contact_target_minutes ?: 30);
        $escalated = 0;

        $leads = Lead::query()
            ->whereNull('history_imported_at')
            ->whereNull('assigned_to')
            ->whereNull('unassigned_escalated_at')
            ->whereNull('first_contact_at')
            ->whereNotIn('status', array_map(fn (LeadStatus $s) => $s->value, array_filter(LeadStatus::cases(), fn (LeadStatus $s) => $s->isClosed())))
            ->with(['project:id,automation_settings,scoring'])
            ->orderByDesc('created_at')
            ->limit(500)
            ->get();

        foreach ($leads as $lead) {
            $lead->setRelation('tenant', $tenant);
            $age = $hours->minutesBetween($lead->created_at, now());

            if ($age < ProjectSettings::firstContactTarget($lead, $workspaceTarget)) {
                continue;
            }

            $lead->forceFill(['unassigned_escalated_at' => now()])->saveQuietly();
            $this->activities->log($lead, ActivityType::NoteAdded, null,
                "عميل بلا مسؤول بعد {$age} دقيقة — تم إبلاغ الإدارة",
                ['by' => 'sla', 'sla' => 'unassigned', 'age_minutes' => $age, 'reason' => $lead->unassigned_reason]);
            $this->tell($this->management($lead), $lead, SlaBreachNotification::UNASSIGNED, $age);
            AlertLedger::raise("sla:unassigned:{$lead->id}", 525600, 1440);
            $escalated++;
        }

        return $escalated;
    }

    /**
     * The lead's own first-contact deadline passed and nobody has reached out: the managers are told, once.
     *
     * The deadline is the lead's own ({@see FirstContactDeadline}: workspace, project, source and priority, in working
     * minutes), not a workspace-wide number. The escalation fence is `sla_escalated_at`, claimed with a conditional
     * update, so this sweep, the age-based rung above and a retried or racing run say it once between them. Rules only.
     *
     * @return int how many leads were escalated by this run
     */
    public function escalateMissedDeadlines(Tenant $tenant): int
    {
        $settings = $tenant->settings;

        if (! $settings) {
            return 0;
        }

        $this->context->set($tenant);
        $escalated = 0;

        $leads = Lead::query()
            ->whereNull('history_imported_at')
            ->whereNull('first_contact_at')
            ->whereNull('sla_escalated_at')
            ->whereNotNull('assigned_to')
            ->whereIn('status', [LeadStatus::New->value, LeadStatus::Contacted->value])
            ->with(['project:id,automation_settings,scoring', 'assignee'])
            ->orderBy('created_at')
            ->limit(500)
            ->get();

        foreach ($leads as $lead) {
            $lead->setRelation('tenant', $tenant);
            $deadline = FirstContactDeadline::for($lead, $settings);

            if ($deadline === null || $deadline['state'] !== 'breached') {
                continue;
            }

            // The first to move the fence owns the announcement; a second run finds it gone.
            $claimed = Lead::query()->whereKey($lead->id)->whereNull('sla_escalated_at')->update(['sla_escalated_at' => now()]);

            if ($claimed !== 1) {
                continue;
            }

            $late = abs($deadline['minutes_left']);
            $this->activities->log($lead, ActivityType::NoteAdded, null,
                "فاتت مهلة أول تواصل ({$deadline['target_minutes']} دقيقة) — تم إبلاغ الإدارة",
                ['by' => 'sla', 'sla' => 'deadline', 'target_minutes' => $deadline['target_minutes'], 'late_minutes' => $late, 'basis' => $deadline['basis']]);
            $this->tell($this->management($lead), $lead, SlaBreachNotification::DEADLINE, $late);
            AlertLedger::raise("sla:deadline:{$lead->id}", 525600, 1440);
            $escalated++;
        }

        return $escalated;
    }

    /**
     * What happens after the first word: an alert about a lead nobody owns, or nobody reached, stays open until that
     * is no longer true. Resolved ones close (so a return is news again); one still open a day later is said once more
     * to the managers, louder. Nothing here tells a person who has not been told already.
     *
     * @return array{closed:int, escalated:int}
     */
    public function followThrough(Tenant $tenant): array
    {
        $this->context->set($tenant);
        $out = ['closed' => 0, 'escalated' => 0];

        foreach (['new_lead:' => 'new', 'sla:unassigned:' => 'unassigned', 'sla:deadline:' => 'deadline', 'hot_lead:' => 'hot', 'reply:' => 'reply', 'approval:' => 'approval'] as $prefix => $kind) {
            foreach (AlertLedger::openKeys($prefix, 500) as $key) {
                $lead = Lead::query()->with('assignee')->find((int) substr($key, strlen($prefix)));
                $resolved = $lead === null
                    || $lead->status?->isClosed()
                    || ($kind === 'reply' && $this->answered($lead))
                    || ($kind === 'approval' && ! $this->awaitsApproval($lead))
                    || (! in_array($kind, ['reply', 'approval'], true) && $lead->first_contact_at !== null)
                    || ($kind === 'hot' ? $lead->temperature?->value !== 'hot' : (in_array($kind, ['new', 'unassigned'], true) && $lead->assigned_to !== null));

                if ($resolved) {
                    $out['closed'] += AlertLedger::recover($key) ? 1 : 0;

                    continue;
                }

                $after = in_array($kind, ['hot', 'reply'], true) ? 120 : 1440;

                if (AlertLedger::raise($key, $after, $after) !== AlertLedger::ESCALATE) {
                    continue;
                }

                $lead->setRelation('tenant', $tenant);

                if (in_array($kind, ['reply', 'approval'], true)) {
                    foreach ($this->management($lead) as $person) {
                        $person->notify(new ImportantNotification(
                            $kind === 'reply' ? 'customer_reply' : 'message_approval_needed',
                            $kind === 'reply' ? 'عميل ينتظر ردًّا' : 'رسالة ما زالت بانتظار القرار',
                            $kind === 'reply' ? "{$lead->full_name} كتب لكم ولم يُرد عليه بعد." : "رسالة إلى {$lead->full_name} ما زالت بانتظار موافقتك.",
                            $lead->uuid, $kind === 'reply' ? "/leads/{$lead->uuid}" : '/automation?tab=history', 'critical',
                        ));
                    }
                } else {
                    $this->tell($this->management($lead), $lead, SlaBreachNotification::ESCALATE, (int) $lead->created_at->diffInMinutes(now()));
                }

                $out['escalated']++;
            }
        }

        return $out;
    }

    /** The last word in the conversation is ours. */
    private function answered(Lead $lead): bool
    {
        return LeadMessage::query()->where('lead_id', $lead->id)->orderByDesc('id')->first(['id', 'direction'])?->direction === MessageDirection::Outbound;
    }

    /** A message to this customer still waits for a person's decision. */
    private function awaitsApproval(Lead $lead): bool
    {
        return AutomationActionLog::query()->where('lead_id', $lead->id)->where('result', AutomationActionLog::NEEDS_HUMAN)->whereNull('decided_at')->exists();
    }

    private function maybeRemind(Lead $lead, $settings, int $age): int
    {
        $after = (int) $settings->sla_remind_after_minutes;

        if ($after <= 0 || $age < $after || $lead->sla_reminded_at) {
            return 0;
        }

        $lead->forceFill(['sla_reminded_at' => now()])->saveQuietly();
        $this->activities->log($lead, ActivityType::NoteAdded, null,
            "تذكير آلي: ما تواصلنا معه بعد {$age} دقيقة",
            ['by' => 'sla', 'sla' => 'remind', 'age_minutes' => $age]);

        /*
         * The rung that reaches a person.
         *
         * This wrote "تذكير آلي" into the lead's timeline and sent nothing, so
         * the reminder arrived only for somebody already looking at the lead
         * they had not contacted. A reminder nobody receives is not a reminder,
         * and the whole ladder exists because nobody is looking.
         */
        $this->tell($lead->assignee ? [$lead->assignee] : [], $lead, SlaBreachNotification::REMIND, $age);
        LeadSignal::dispatch($lead, 'lead.sla_breached', ['age_minutes' => $age]);

        return 1;
    }

    private function maybeEscalate(Lead $lead, $settings, int $age): int
    {
        $after = (int) $settings->sla_escalate_after_minutes;

        if ($after <= 0 || $age < $after || $lead->sla_escalated_at) {
            return 0;
        }

        $lead->forceFill(['sla_escalated_at' => now()])->saveQuietly();
        $this->activities->log($lead, ActivityType::NoteAdded, null,
            "تصعيد آلي للإدارة: {$age} دقيقة بلا تواصل",
            ['by' => 'sla', 'sla' => 'escalate', 'age_minutes' => $age]);

        // It said "للإدارة" and told the management nothing. An escalation that
        // only the escalated-about can see is not an escalation.
        $this->tell($this->management($lead), $lead, SlaBreachNotification::ESCALATE, $age);

        return 1;
    }

    /**
     * The last rung: take the lead back and give it to someone else. Skipped
     * when there is nobody else — moving a lead from the only rep to the only
     * rep churns the timeline and changes nothing.
     */
    private function maybeReassign(Lead $lead, $settings, int $age): int
    {
        $after = (int) $settings->sla_reassign_after_minutes;
        // How many hand-overs a silent lead gets. One is what every workspace had before the setting existed.
        $max = max(1, (int) ($settings->sla_reassign_max ?? 1));
        $done = max((int) $lead->sla_reassign_count, $lead->sla_reassigned_at ? 1 : 0);

        if ($after <= 0 || $age < $after || $done >= $max) {
            return 0;
        }

        // The next hand-over waits a full interval from the last one, in the same working minutes.
        if ($done > 0 && $lead->sla_reassigned_at
            && BusinessHours::for($settings)->minutesBetween(Carbon::parse($lead->sla_reassigned_at), now()) < $after) {
            return 0;
        }

        $previous = $lead->assigned_to;
        $next = $this->nextAssignee($lead, $this->heldBefore($lead));

        if (! $next || $next->id === $previous) {
            return 0;
        }

        $lead->forceFill(['sla_reassigned_at' => now(), 'sla_reassign_count' => $done + 1])->saveQuietly();
        $this->assignment->assign($lead, $next, null, true);

        $this->activities->log($lead, ActivityType::Assigned, null,
            "إعادة إسناد آلية بعد {$age} دقيقة بلا تواصل",
            ['by' => 'sla', 'sla' => 'reassign', 'from' => $previous, 'to' => $next->id, 'age_minutes' => $age, 'round' => $done + 1]);

        return 1;
    }

    /**
     * @param  iterable<User>  $people
     */
    private function tell(iterable $people, Lead $lead, string $stage, int $age): void
    {
        foreach ($people as $person) {
            $person->notify(new SlaBreachNotification($lead, $stage, $age));
        }
    }

    /**
     * Who hears an escalation.
     *
     * The owner is left out on purpose: they have already had the reminder,
     * and the point of this rung is that somebody else now knows.
     *
     * @return Collection<int, User>
     */
    private function management(Lead $lead): Collection
    {
        return User::where('tenant_id', $lead->tenant_id)
            ->whereIn('role', [Role::Admin->value, Role::Manager->value])
            ->where('is_active', true)
            ->when($lead->assigned_to, fn ($q) => $q->where('id', '!=', $lead->assigned_to))
            ->get()
            ->filter(fn (User $user) => $user->reaches($lead->project_id))
            ->values();
    }

    /**
     * People this lead was already taken from by the SLA: a second hand-over must not send it back to someone who
     * let it sit.
     *
     * @return array<int,int>
     */
    private function heldBefore(Lead $lead): array
    {
        return $lead->activities()->where('type', ActivityType::Assigned->value)->get(['meta'])
            ->map(fn ($a) => (($a->meta['by'] ?? null) === 'sla') ? ($a->meta['from'] ?? null) : null)
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Someone other than the current owner and anyone it was already taken from, by the company's routing.
     *
     * @param  array<int,int>  $excluding
     */
    private function nextAssignee(Lead $lead, array $excluding = []): ?User
    {
        $tenant = $lead->tenant;

        if (! $tenant) {
            return null;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            // By the company's own routing, so the lead stays with the project's team.
            $candidate = $this->assignment->byStrategy($tenant, $lead);

            if (! $candidate) {
                return null;
            }

            if ($candidate->id !== $lead->assigned_to && ! in_array($candidate->id, $excluding, true)) {
                return $candidate;
            }
        }

        return null;
    }
}
