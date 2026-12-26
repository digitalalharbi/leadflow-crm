<?php

namespace App\Domain\Leads;

use App\Domain\Visits\ReservationService;
use App\Domain\Visits\VisitWorkflow;
use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Events\LeadLost;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadQualified;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One rep keystroke, everything that must follow it.
 *
 * The product's whole claim is that a salesperson should press one thing and
 * the system should do the rest: record what happened, move the stage, book the
 * next step, let the automation rules see it. Before this, a rep who spoke to a
 * lead had to log a contact, then change the status, then remember to create a
 * follow-up — three screens, and the third one is the one people skip. A lead
 * with no next step is a lead nobody calls again.
 *
 * Each outcome below therefore answers three questions at once: what happened,
 * where the lead now sits, and when somebody touches it next. The answers are
 * in one table so they can be read as a policy rather than reconstructed from
 * six branches.
 */
class OutcomeRecorder
{
    /**
     * The outcomes a rep can record, and what each one means.
     *
     * `stage` is a floor, not an assignment: an outcome never drags a lead
     * backwards. Telling the system "interested" about a lead already at
     * negotiation must not demote it to qualified — that would lose work
     * somebody has already done, silently, as a reward for using the button.
     *
     * `followUpHours` of null means no next step is implied; `0` means the
     * lead is finished and any pending step should be closed.
     */
    private const OUTCOMES = [
        'interested' => [
            'stage' => LeadStatus::Qualified,
            'activity' => ActivityType::QualificationUpdated,
            'followUpHours' => 48,
            'label' => 'مهتم',
        ],
        'reservation' => [
            'stage' => LeadStatus::Negotiation,
            'activity' => ActivityType::ReservationCreated,
            'followUpHours' => 24,
            'label' => 'حجز وحدة',
        ],
        // Spoke to them, and nothing more decided: the stage floor is Contacted, and a reminder tomorrow so it is not left there.
        'contacted' => [
            'stage' => LeadStatus::Contacted,
            'activity' => ActivityType::Contacted,
            'followUpHours' => 24,
            'label' => 'تم التواصل',
        ],
        'call_later' => [
            'stage' => LeadStatus::Contacted,
            'activity' => ActivityType::Called,
            'followUpHours' => 24,
            'label' => 'أعاود الاتصال',
        ],
        'no_answer' => [
            'stage' => LeadStatus::Contacted,
            'activity' => ActivityType::NoAnswer,
            'followUpHours' => 3,
            'label' => 'لم يرد',
        ],
        'meeting_booked' => [
            'stage' => LeadStatus::Appointment,
            'activity' => ActivityType::AppointmentCreated,
            'followUpHours' => null,
            'label' => 'تم حجز موعد',
        ],
        'won' => [
            'stage' => LeadStatus::Won,
            'activity' => ActivityType::Won,
            'followUpHours' => 0,
            'label' => 'تم البيع',
        ],
        'lost' => [
            'stage' => LeadStatus::Lost,
            'activity' => ActivityType::Lost,
            'followUpHours' => 0,
            'label' => 'خسارة',
        ],
        'not_interested' => [
            'stage' => LeadStatus::Lost,
            'activity' => ActivityType::Lost,
            'followUpHours' => 0,
            'label' => 'غير مهتم',
        ],
        'invalid' => [
            'stage' => LeadStatus::Invalid,
            'activity' => ActivityType::StatusChanged,
            'followUpHours' => 0,
            'label' => 'رقم خاطئ',
        ],
    ];

    /**
     * What the rep's word does to the interest level: a person's "interested" is a floor and "not
     * interested" forces cold, over whatever the numbers say.
     */
    /**
     * What an outcome says about the attempt to reach the customer. A word a rep records after a conversation is a
     * reach; "I'll call again" and "lost" are not claims that the customer was reached.
     */
    private const ATTEMPT = [
        'interested' => 'reached', 'reservation' => 'reached', 'contacted' => 'reached', 'meeting_booked' => 'reached',
        'won' => 'reached', 'not_interested' => 'reached', 'call_later' => 'callback',
        'no_answer' => 'no_answer', 'invalid' => 'wrong_number',
    ];

    private const OVERRIDES = ['interested' => 'interested', 'not_interested' => 'not_interested'];

    public function __construct(private readonly ActivityLogger $activities) {}

    /** @return array<int,string> */
    public static function available(): array
    {
        return array_keys(self::OUTCOMES);
    }

    public static function knows(string $outcome): bool
    {
        return isset(self::OUTCOMES[$outcome]);
    }

    /**
     * @return array{lead: Lead, stage_changed: bool, follow_up: ?FollowUp, summary: string}
     */
    /**
     * `$details` is what the tap alone cannot say: a sale's value, a loss's reason, a booked visit's time, a reminder's
     * chosen time. Each lands on the record it belongs to, in the same transaction.
     *
     * @param  array{deal_value?: float|int|string|null, lost_reason_id?: string|null, appointment_at?: string|null, follow_up_at?: string|null}  $details
     */
    public function record(Lead $lead, string $outcome, User $actor, ?string $note = null, string $via = 'work_queue', array $details = []): array
    {
        $spec = self::OUTCOMES[$outcome];
        $from = $lead->status;

        // Losing always says why, for every caller (the work queue, a visit, deal closing, a job), not only for the HTTP request that validated it.
        if ($spec['stage'] === LeadStatus::Lost && blank($details['lost_reason_id'] ?? null)) {
            throw ValidationException::withMessages(['lost_reason_id' => ['A lost reason is required when marking a lead as lost.']]);
        }

        return DB::transaction(function () use ($lead, $spec, $outcome, $actor, $note, $from, $via, $details) {
            $this->activities->log($lead, $spec['activity'], $actor,
                $note ?: $spec['label'],
                ['outcome' => $outcome, 'via' => $via] + (isset(self::ATTEMPT[$outcome]) ? ['attempt_outcome' => self::ATTEMPT[$outcome]] : []));

            /*
             * Recording an outcome is the act of having worked the lead.
             *
             * `last_contact_at` is what the product means by "when did anybody
             * last do anything with this lead", and the status endpoint, the
             * follow-up screen and WhatsApp all set it. The work queue — where
             * a rep spends the whole day — did not, so a lead called every
             * morning for a week read as untouched since the day it arrived.
             *
             * Three things read that column and all three were wrong about the
             * same leads: the data-quality screen listing stale leads, the
             * re-engagement filter, and `minutes_since_last_contact` — which a
             * rule uses to escalate a lead nobody has called, and so escalated
             * the ones being called hardest.
             *
             * An unanswered call counts. The product already treats one as
             * contact: "no answer" moves the lead to `contacted`, and that
             * status is in `impliesContactWasMade`.
             */
            $lead->last_contact_at = now();

            // The sale's value and the loss's reason travel with the stage change, so the events it fires carry them.
            if ($outcome === 'won' && filled($details['deal_value'] ?? null)) {
                $lead->deal_value_minor = (int) round((float) $details['deal_value'] * 100);
            }

            if (in_array($outcome, ['lost', 'not_interested'], true) && filled($details['lost_reason_id'] ?? null)) {
                $lead->lost_reason_id = LostReason::where('uuid', $details['lost_reason_id'])->firstOrFail()->id;
            }

            $stageChanged = $this->advance($lead, $spec['stage']);

            $followUp = $this->scheduleNextStep($lead, $spec['followUpHours'], $actor, $spec['label'], $via,
                filled($details['follow_up_at'] ?? null) ? Carbon::parse($details['follow_up_at']) : null);

            // A booked visit is a real visit on the schedule, not only a word on the timeline.
            if ($outcome === 'meeting_booked' && filled($details['appointment_at'] ?? null)) {
                app(VisitWorkflow::class)->book($lead, $actor, Carbon::parse($details['appointment_at']));
                $stageChanged = $stageChanged || $lead->fresh()->status !== $from;
            }

            if ($outcome === 'reservation') {
                $this->reserve($lead, $actor);
            }

            if (isset(self::OVERRIDES[$outcome])) {
                // Quietly: it is a statement about the lead's interest, not an edit to its data.
                Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['interest_override' => self::OVERRIDES[$outcome]]);
            }

            $lead->refresh();
            InterestEngine::touch($lead->id, 'outcome');
            $lead->refresh();

            /*
             * Announced whether or not the stage moved.
             *
             * `announce()` only fires when the lead advances, so "no answer"
             * and "call later" — the two most common outcomes on a call list —
             * reached the automation engine as nothing at all. A workspace
             * could not write "after two unanswered calls, send a WhatsApp",
             * which is most of what a follow-up sequence is for.
             */
            LeadOutcomeRecorded::dispatch($lead, $outcome, $actor);

            if ($stageChanged) {
                $this->announce($lead, $from, $actor, $outcome);
            }

            return [
                'lead' => $lead,
                'stage_changed' => $stageChanged,
                'follow_up' => $followUp,
                'summary' => $this->summarise($spec, $stageChanged, $followUp),
            ];
        });
    }

    /** Holds a unit for the lead — one open reservation at a time, the one they asked about if it is still on the market. */
    private function reserve(Lead $lead, User $actor): void
    {
        $service = app(ReservationService::class);

        try {
            $service->create($lead, $actor);
        } catch (ValidationException) {
            // The unit they asked about is gone: the hold is made without one rather than not at all.
            $lead->forceFill(['interested_property_id' => null])->saveQuietly();
            $service->create($lead, $actor);
        }
    }

    /** Moves the lead forward only. Never backwards — see OUTCOMES. */
    private function advance(Lead $lead, LeadStatus $floor): bool
    {
        // A closed lead is the one exception: "won" and "lost" are decisions,
        // not progress, so they apply even to a lead further along the board.
        $isDecision = $floor->isClosed();

        if (! $isDecision && $lead->status->position() >= $floor->position()) {
            // Saved anyway: the outcome touched the lead even when it moved no
            // stage, and "no answer" on an already-contacted lead is the most
            // common outcome there is.
            $lead->save();

            return false;
        }

        if ($lead->status === $floor) {
            $lead->save();

            return false;
        }

        $lead->update(['status' => $floor]);

        return true;
    }

    private function scheduleNextStep(Lead $lead, ?int $hours, User $actor, string $label, string $via = 'work_queue', ?Carbon $at = null): ?FollowUp
    {
        if ($hours === null) {
            return null;
        }

        // A finished lead keeps no open step. Chasing a customer who already
        // bought is the complaint that costs a workspace its trust in the tool.
        if ($hours === 0) {
            // One at a time rather than a mass update: a query-builder update
            // fires no model events, and the lead's `next_follow_up_at` is
            // derived from those. A closed lead would have kept pointing at a
            // reminder that no longer exists.
            FollowUp::where('lead_id', $lead->id)->where('status', FollowUp::PENDING)
                ->get()
                ->each(fn (FollowUp $followUp) => $followUp->update(['status' => FollowUp::CANCELLED]));

            return null;
        }

        // One open step at a time: stacking a second reminder on a lead that
        // already has one produces two notifications for one piece of work.
        $pending = FollowUp::where('lead_id', $lead->id)->where('status', FollowUp::PENDING)->first();

        if ($pending) {
            // The rep chose when to call again: the open reminder moves there rather than a second one stacking up.
            if ($at !== null && ! $pending->due_at->equalTo($at)) {
                $pending->update(['due_at' => $at]);

                return $pending;
            }

            // The call that was promised has just been made: the reminder is done, and the lead is not left
            // "overdue" by the very call that answered it. A reminder still in the future stays as it is.
            if ($pending->due_at->isFuture()) {
                return $pending;
            }

            $pending->update(['status' => FollowUp::COMPLETED, 'completed_at' => now()]);
        }

        $followUp = FollowUp::create([
            'lead_id' => $lead->id,
            'assigned_to' => $lead->assigned_to ?? $actor->id,
            'created_by' => $actor->id,
            'due_at' => $at ?? now()->addHours($hours),
            'note' => $label,
            'status' => FollowUp::PENDING,
        ]);

        /*
         * `follow_up_created` was logged only by the follow-ups screen, and
         * almost nobody books a follow-up there: they come from this button and
         * from automation rules. So the lead's story went straight from "no
         * answer" to a reminder that appeared from nowhere, and the one place
         * that is supposed to hold the whole account of a lead held neither the
         * most common reminder nor the reason for it.
         */
        $this->activities->log($lead, ActivityType::FollowUpCreated, $actor, $label, [
            'via' => $via,
            'due_at' => $followUp->due_at->toIso8601String(),
        ]);

        return $followUp;
    }

    /** Lets the automation rules see what the rep just did. */
    private function announce(Lead $lead, LeadStatus $from, User $actor, string $outcome): void
    {
        LeadStageChanged::dispatch($lead, $from, $lead->status, $actor, ['outcome' => $outcome]);

        match ($lead->status) {
            LeadStatus::Won => LeadWon::dispatch($lead, $actor, ['outcome' => $outcome]),
            LeadStatus::Lost, LeadStatus::Invalid => LeadLost::dispatch($lead, $actor, ['outcome' => $outcome]),
            LeadStatus::Qualified => LeadQualified::dispatch($lead, $actor, ['outcome' => $outcome]),
            default => null,
        };
    }

    private function summarise(array $spec, bool $stageChanged, ?FollowUp $followUp): string
    {
        $parts = [$spec['label']];

        if ($stageChanged) {
            $parts[] = 'المرحلة: '.$spec['stage']->value;
        }

        if ($followUp) {
            $parts[] = 'المتابعة: '.$followUp->due_at->format('Y-m-d H:i');
        }

        return implode(' · ', $parts);
    }
}
