<?php

namespace App\Domain\Sequences;

use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Qualification\QualificationEngine;
use App\Domain\Sla\BusinessHours;
use App\Enums\ActivityType;
use App\Enums\QualificationStatus;
use App\Enums\Role;
use App\Events\Contracts\LeadDomainEvent;
use App\Events\LeadSignal;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SlaBreachNotification;
use App\Services\Leads\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tries a lead again, and again, until somebody reaches it, it is over, or a manager has been told.
 *
 * It needs neither AI nor a messaging channel: each attempt is a person's follow-up on the person's own list,
 * re-timed to the gap the workspace chose and, when asked, pushed into working hours. It is the only thing that
 * counts the attempts, so the rep's one keystroke ("no answer") is all it takes to move the lead along.
 *
 *  - One active run per lead (the database refuses a second), one open follow-up per run: no overlap, no duplicates.
 *  - Every transition names the fence it saw and only the first to move it wins; each step of the log, and each
 *    announcement, carries a key written once. A retried job, a sweep and an event that race do the thing once.
 *  - It stops, never carries on, when the customer replied or withdrew consent, the lead is closed or judged
 *    not a fit, a person said "not interested" or "wrong number", or the sequence was switched off.
 *  - "Reached" (a conversation happened) completes it; "no answer" is the only outcome that counts as an unanswered
 *    attempt, so a manager is never told about a lead somebody actually spoke to.
 */
class ContactSequenceEngine
{
    /** Outcomes that mean a person was reached: the sequence has done its job. */
    public const REACHED = ['contacted', 'call_later', 'interested', 'reservation', 'meeting_booked'];

    /** Outcomes that end the chase for good. */
    public const OVER = ['won', 'lost', 'not_interested', 'invalid'];

    /** The wait after a failed step, in minutes: 5, 30, 180 — then the run is marked failed and managers are told. */
    public const BACKOFF = [5, 30, 180];

    public function __construct(private ActivityLogger $activities, private TenantContext $context) {}

    // --------------------------------------------------------------------------------------------- events

    public function onEvent(LeadDomainEvent $event): void
    {
        $lead = $event->lead()->fresh();

        if (! $lead) {
            return;
        }

        match ($event->name()) {
            'lead.created', 'lead.assigned' => $this->start($lead),
            'lead.outcome_recorded' => $this->outcome($lead, (string) ($event->context['outcome'] ?? '')),
            'lead.replied' => $this->repliedAfterUnreachable($lead) ?: $this->stopFor($lead, 'replied'),
            'lead.consent_revoked' => $this->stopFor($lead, 'consent_revoked'),
            'lead.stage_changed', 'lead.won', 'lead.lost' => $lead->status?->isClosed() ? $this->stopFor($lead, 'closed') : null,
            'lead.qualification_changed' => match ($event->context['to'] ?? null) {
                // The lead is a buyer now: the contact job is done. A "no" or "unreachable" ends it without a win.
                'qualified' => ($run = $this->active($lead)) ? $this->finish($run, ContactSequenceRun::COMPLETED, 'qualified', 'completed', 'تأهّل العميل') : null,
                'not_qualified', 'unreachable' => $this->stopFor($lead, 'qualification'),
                default => null,
            },
            default => null,
        };
    }

    /** The sequence that applies to this lead: its project's own, else the workspace's default. Null when none is on. */
    public function sequenceFor(Lead $lead): ?ContactSequence
    {
        $own = $lead->project_id ? ContactSequence::query()->where('project_id', $lead->project_id)->first() : null;
        $sequence = $own ?? ContactSequence::query()->whereNull('project_id')->first();

        return $sequence && $sequence->is_enabled ? $sequence : null;
    }

    public function start(Lead $lead): ?ContactSequenceRun
    {
        if ($lead->trashed() || $lead->status?->isClosed() || $lead->history_imported_at !== null) {
            return null;
        }

        $sequence = $this->sequenceFor($lead);

        if (! $sequence) {
            return null;
        }

        $active = ContactSequenceRun::query()->where('lead_id', $lead->id)->where('status', ContactSequenceRun::ACTIVE)->first();

        if ($active) {
            // The lead changed hands: the open follow-up goes with it, nothing new is created.
            if ($active->follow_up_id && $lead->assigned_to) {
                FollowUp::query()->whereKey($active->follow_up_id)->where('status', FollowUp::PENDING)->update(['assigned_to' => $lead->assigned_to]);
            }

            return $active;
        }

        $due = $this->when($sequence, $lead, $sequence->first_due_minutes);

        try {
            return DB::transaction(function () use ($lead, $sequence, $due) {
                $run = ContactSequenceRun::create([
                    'lead_id' => $lead->id, 'contact_sequence_id' => $sequence->id, 'sequence_version' => $sequence->version,
                    'status' => ContactSequenceRun::ACTIVE, 'next_due_at' => $due,
                ]);

                $run->forceFill(['follow_up_id' => $this->book($lead, $due, 1)->id])->save();
                $this->step($run, 'started', 0, 'ok', 'بدأ تسلسل المتابعة');

                return $run;
            });
        } catch (QueryException $e) {
            // Two workers started the same lead at once: the index let one in. The other has nothing to do.
            if ($this->isUniqueViolation($e)) {
                return null;
            }

            throw $e;
        }
    }

    /** The rep recorded what happened. */
    public function outcome(Lead $lead, string $outcome): void
    {
        $run = $this->active($lead);

        if (! $run) {
            return;
        }

        if (in_array($outcome, self::REACHED, true)) {
            $this->finish($run, ContactSequenceRun::COMPLETED, 'reached', 'completed', 'تم الوصول للعميل');

            return;
        }

        if (in_array($outcome, self::OVER, true)) {
            $this->finish($run, ContactSequenceRun::STOPPED, $outcome, 'stopped', 'انتهت المتابعة: '.$outcome);

            return;
        }

        if ($outcome !== 'no_answer') {
            return;
        }

        $sequence = $run->sequence;
        $attempt = $run->attempts + 1;

        // The same recorded outcome reaching us twice (a retried job) is one attempt: the moment it was recorded is its key.
        $key = 'attempt:'.($lead->last_contact_at?->timestamp ?? 0);

        try {
            DB::transaction(function () use ($run, $attempt, $key) {
                // The first to move the fence counts this attempt; a stale reader finds the fence gone.
                if (! $this->claim($run, ['attempts' => $attempt, 'missed' => 0]) || ! $this->step($run, 'attempt', $attempt, 'ok', "محاولة {$attempt}: لم يرد", $key)) {
                    throw new \RuntimeException('replayed');
                }
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'replayed') {
                return;
            }

            throw $e;
        }

        if ($attempt >= $sequence->max_attempts) {
            $this->exhaust($run->fresh(), 'attempts');

            return;
        }

        $due = $this->when($sequence, $lead, $sequence->gapAfter($attempt));
        $this->retime($run->fresh(), $lead, $due, $attempt + 1);
    }

    /** The sequence was switched off: every lead still being chased under it is let go, now rather than at the next sweep. */
    public function disable(ContactSequence $sequence): int
    {
        $stopped = 0;

        ContactSequenceRun::query()->where('contact_sequence_id', $sequence->id)->where('status', ContactSequenceRun::ACTIVE)->each(function (ContactSequenceRun $run) use (&$stopped) {
            $this->finish($run, ContactSequenceRun::STOPPED, 'rule_disabled', 'stopped', 'أُوقف التسلسل');
            $stopped++;
        });

        return $stopped;
    }

    /** Something ended the chase. Quiet when there was none. */
    public function stopFor(Lead $lead, string $reason): void
    {
        $run = $this->active($lead);

        if ($run) {
            $this->finish($run, ContactSequenceRun::STOPPED, $reason, 'stopped', 'أوقف التسلسل: '.$reason);
        }
    }

    // --------------------------------------------------------------------------------------------- the sweep

    /**
     * Run by the scheduler, inside nobody's request: finds steps that were due and not acted on, and ends the
     * runs a switched-off sequence or a finished lead should no longer have. One run failing never stops the rest.
     *
     * @return array{missed:int, exhausted:int, stopped:int, failed:int}
     */
    public function sweep(Tenant $tenant): array
    {
        $counts = ['missed' => 0, 'exhausted' => 0, 'stopped' => 0, 'failed' => 0];

        $this->context->withTenant($tenant, function () use (&$counts) {
            $runs = ContactSequenceRun::query()->where('status', ContactSequenceRun::ACTIVE)
                ->where(fn ($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
                ->with(['sequence', 'lead'])->orderBy('id')->limit(500)->get();

            foreach ($runs as $run) {
                try {
                    $result = $this->sweepOne($run);

                    if ($result !== null) {
                        $counts[$result]++;
                    }
                } catch (\Throwable $e) {
                    $counts['failed']++;
                    $this->fail($run, $e);
                }
            }
        });

        return $counts;
    }

    /** @return ?string the counter this run moved, or null when nothing was due */
    private function sweepOne(ContactSequenceRun $run): ?string
    {
        $lead = $run->lead;
        $sequence = $run->sequence;

        if (! $lead || $lead->trashed() || $lead->status?->isClosed()) {
            $this->finish($run, ContactSequenceRun::STOPPED, 'closed', 'stopped', 'أُغلق العميل');

            return 'stopped';
        }

        if (! $sequence || ! $sequence->is_enabled) {
            $this->finish($run, ContactSequenceRun::STOPPED, 'rule_disabled', 'stopped', 'أُوقف التسلسل');

            return 'stopped';
        }

        if ($lead->whatsapp_opt_out_at !== null && $lead->email_opt_out_at !== null) {
            $this->finish($run, ContactSequenceRun::STOPPED, 'consent_revoked', 'stopped', 'سحب العميل موافقته');

            return 'stopped';
        }

        if ($run->next_due_at === null || $run->next_due_at->copy()->addMinutes($sequence->missed_grace_minutes)->isFuture()) {
            return null;
        }

        // The rep already did it (the follow-up was completed without an outcome): nothing was missed.
        $open = $run->follow_up_id ? FollowUp::query()->whereKey($run->follow_up_id)->where('status', FollowUp::PENDING)->exists() : false;

        if (! $open && $run->follow_up_id) {
            $this->retime($run, $lead, $this->when($sequence, $lead, $sequence->gapAfter(max(1, $run->attempts))), $run->attempts + 1);

            return null;
        }

        $missed = $run->missed + 1;

        if (! $this->claim($run, ['missed' => $missed])) {
            return null;
        }

        // The manager hears of the FIRST miss; the key makes a retried sweep say nothing the second time.
        if ($this->step($run, 'missed', $missed, 'ok', "خطوة متأخرة ({$missed})")) {
            $this->tellManagers($lead, SlaBreachNotification::ESCALATE, $this->lateMinutes($run));
            $this->step($run, 'escalated', $missed, 'ok', 'أُبلغ المدير');
        }

        if ($missed >= $sequence->max_missed) {
            $this->exhaust($run->fresh(), 'missed');

            return 'exhausted';
        }

        $this->retime($run->fresh(), $lead, $this->when($sequence, $lead, $sequence->gapAfter(max(1, $run->attempts + 1))), $run->attempts + 1);

        return 'missed';
    }

    /** A step that threw: written down, tried again after a growing wait, and a manager told when the tries are spent. */
    private function fail(ContactSequenceRun $run, \Throwable $e): void
    {
        $failures = $run->failures + 1;
        $why = mb_substr($e->getMessage(), 0, 240);

        Log::warning('contact_sequence_step_failed', ['run' => $run->id, 'lead' => $run->lead_id, 'error' => $why]);

        $delay = self::BACKOFF[min($failures, count(self::BACKOFF)) - 1];
        $spent = $failures > count(self::BACKOFF);

        ContactSequenceRun::query()->whereKey($run->id)->where('status', ContactSequenceRun::ACTIVE)->update([
            'failures' => $failures, 'last_error' => $why, 'retry_at' => now()->addMinutes($delay),
            'status' => $spent ? ContactSequenceRun::FAILED : ContactSequenceRun::ACTIVE,
            'ended_at' => $spent ? now() : null, 'updated_at' => now(),
        ]);

        $this->step($run, 'failed', $failures, 'error', $why);

        if ($spent) {
            ImportantAlerts::automationFailed(null, 'تسلسل المتابعة', $why);
        }
    }

    /** A person, or a manager, retries ONE failed run: it comes back to active and the next sweep picks it up. */
    public function retry(ContactSequenceRun $run): bool
    {
        if (! in_array($run->status, [ContactSequenceRun::FAILED, ContactSequenceRun::ACTIVE], true) || $run->failures === 0) {
            return false;
        }

        $lead = $run->lead;

        if (! $lead || $lead->trashed() || $lead->status?->isClosed()) {
            return false;
        }

        $moved = ContactSequenceRun::query()->whereKey($run->id)->where('fence', $run->fence)->update([
            'status' => ContactSequenceRun::ACTIVE, 'failures' => 0, 'retry_at' => null, 'last_error' => null, 'ended_at' => null,
            'fence' => $run->fence + 1, 'updated_at' => now(),
        ]);

        if ($moved === 1) {
            $this->step($run, 'retried', $run->fence + 1, 'ok', 'أُعيدت المحاولة يدويًا');
        }

        return $moved === 1;
    }

    // --------------------------------------------------------------------------------------------- transitions

    private function active(Lead $lead): ?ContactSequenceRun
    {
        return ContactSequenceRun::query()->where('lead_id', $lead->id)->where('status', ContactSequenceRun::ACTIVE)->with('sequence')->first();
    }

    /**
     * Move the run only if nobody else has since we read it. Returns whether we are the one that moved it.
     *
     * @param  array<string,mixed>  $changes
     */
    private function claim(ContactSequenceRun $run, array $changes): bool
    {
        $moved = ContactSequenceRun::query()->whereKey($run->id)->where('fence', $run->fence)->where('status', ContactSequenceRun::ACTIVE)
            ->update($changes + ['fence' => $run->fence + 1, 'updated_at' => now()]);

        return $moved === 1;
    }

    private function finish(ContactSequenceRun $run, string $status, string $reason, string $kind, string $detail): void
    {
        if (! $this->claim($run, ['status' => $status, 'stop_reason' => $reason, 'ended_at' => now(), 'next_due_at' => null])) {
            return;
        }

        $this->cancelOpenStep($run);
        $this->step($run, $kind, $run->attempts, 'ok', $detail);
    }

    /** A reply lifts "unreachable": the rules judge the lead again. Returns false so the sequence's own stop still runs. */
    private function repliedAfterUnreachable(Lead $lead): bool
    {
        if ($lead->qualification_status === QualificationStatus::Unreachable) {
            try {
                app(QualificationEngine::class)->apply($lead);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return false;
    }

    private function exhaust(ContactSequenceRun $run, string $why): void
    {
        $lead = $run->lead ?? Lead::query()->find($run->lead_id);

        if (! $this->claim($run, ['status' => ContactSequenceRun::EXHAUSTED, 'stop_reason' => $why, 'ended_at' => now(), 'next_due_at' => null])) {
            return;
        }

        $this->cancelOpenStep($run);

        if (! $lead || ! $this->step($run, 'exhausted', $run->attempts, 'ok', "انتهت المحاولات ({$why})")) {
            return;
        }

        $this->activities->log($lead, ActivityType::NoteAdded, null, "تعذّر الوصول للعميل بعد {$run->attempts} محاولة — أُبلغ المدير", ['by' => 'sequence', 'sequence' => 'exhausted', 'attempts' => $run->attempts]);
        $this->tellManagers($lead, SlaBreachNotification::EXHAUSTED, 0, $run->attempts);

        // The customer never answered: qualification says "unreachable" (only where the workspace's rules are on).
        if ($why === 'attempts') {
            try {
                app(QualificationEngine::class)->markUnreachable($lead, $run->attempts);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // A moment other parts of the product and the rules react to.
        LeadSignal::dispatch($lead, 'lead.contact_exhausted', ['attempts' => $run->attempts, 'why' => $why]);
    }

    /** Move the run's one open follow-up to a new time, or book it if the rep closed it. Never a second one. */
    private function retime(ContactSequenceRun $run, Lead $lead, Carbon $due, int $attempt): void
    {
        $open = FollowUp::query()->where('lead_id', $lead->id)->where('status', FollowUp::PENDING)->orderByDesc('id')->get();

        // The outcome recorder books its own reminder (three hours after "no answer"): the sequence's gap replaces it.
        $keep = $open->first();

        if ($keep) {
            $keep->update(['due_at' => $due, 'assigned_to' => $lead->assigned_to ?? $keep->assigned_to]);
            $open->slice(1)->each(fn (FollowUp $extra) => $extra->update(['status' => FollowUp::CANCELLED]));
        } else {
            $keep = $this->book($lead, $due, $attempt);
        }

        $run->forceFill(['next_due_at' => $due, 'follow_up_id' => $keep->id])->saveQuietly();
        $this->step($run, 'scheduled', $attempt, 'ok', 'موعد المحاولة '.$attempt.': '.$due->format('Y-m-d H:i'));
    }

    private function book(Lead $lead, Carbon $due, int $attempt): FollowUp
    {
        return FollowUp::create([
            'lead_id' => $lead->id, 'assigned_to' => $lead->assigned_to, 'created_by' => null,
            'due_at' => $due, 'note' => "محاولة تواصل {$attempt}", 'status' => FollowUp::PENDING,
        ]);
    }

    private function cancelOpenStep(ContactSequenceRun $run): void
    {
        if ($run->follow_up_id) {
            FollowUp::query()->whereKey($run->follow_up_id)->where('status', FollowUp::PENDING)->get()
                ->each(fn (FollowUp $followUp) => $followUp->update(['status' => FollowUp::CANCELLED]));
        }
    }

    /** The moment `$minutes` from now, moved into working time when the sequence asks for it. */
    private function when(ContactSequence $sequence, Lead $lead, int $minutes): Carbon
    {
        $at = now()->addMinutes(max(1, $minutes));

        if (! $sequence->working_hours_only) {
            return $at;
        }

        $tenant = $lead->tenant ?? Tenant::query()->find($lead->tenant_id);

        return BusinessHours::for($tenant?->settings)->nextOpenAt($at);
    }

    /**
     * Write a step once. Returns true only for the writer that got there first, so the caller can announce
     * (notify, signal) exactly once however many times the same moment is processed.
     */
    private function step(ContactSequenceRun $run, string $kind, int $attempt, string $result, ?string $detail, ?string $key = null): bool
    {
        $key ??= "{$kind}:{$attempt}";

        $made = DB::table('contact_sequence_steps')->insertOrIgnore([
            'tenant_id' => $run->tenant_id, 'contact_sequence_run_id' => $run->id, 'attempt' => $attempt, 'kind' => $kind,
            'result' => $result, 'detail' => $detail !== null ? mb_substr($detail, 0, 255) : null,
            'idempotency_key' => $key, 'created_at' => now(),
        ]);

        return $made === 1;
    }

    private function lateMinutes(ContactSequenceRun $run): int
    {
        return $run->next_due_at ? (int) $run->next_due_at->diffInMinutes(now()) : 0;
    }

    private function tellManagers(Lead $lead, string $stage, int $minutes, int $attempts = 0): void
    {
        $managers = User::query()->where('tenant_id', $lead->tenant_id)->whereIn('role', [Role::Admin->value, Role::Manager->value])
            ->where('is_active', true)->get()->filter(fn (User $user) => $user->reaches($lead->project_id));

        foreach ($managers as $manager) {
            $manager->notify(new SlaBreachNotification($lead, $stage, $minutes, $attempts));
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array($e->getCode(), ['23505', 23505], true);
    }
}
