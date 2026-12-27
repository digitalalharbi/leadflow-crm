<?php

namespace App\Domain\Leads;

use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadScoringService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a lead to a stage — the one place that does it.
 *
 * The lead page, the pipeline and the bulk bar all come here, so a lead moved
 * by ten at a time carries exactly what one moved by hand does: the won/lost
 * bookkeeping, the score, the history rows and the announced event the
 * reports and the ad-platform feedback depend on. Losing a lead always needs
 * a reason.
 */
class StageChanger
{
    public function __construct(
        private ActivityLogger $activities,
        private LeadScoringService $scoring,
        private StageAnnouncer $announcer,
    ) {}

    /**
     * @param  array{lost_reason_id?:?string, lost_note?:?string, deal_value?:mixed, decision_reason?:?string}  $options
     */
    public function change(Lead $lead, LeadStatus $new, User $by, array $options = []): Lead
    {
        $previous = $lead->status;

        if ($new === $previous) {
            return $lead;
        }

        $lead->status = $new;
        $reason = null;

        if ($new === LeadStatus::Lost) {
            $reason = filled($options['lost_reason_id'] ?? null)
                ? LostReason::where('uuid', $options['lost_reason_id'])->first()
                : null;

            if (! $reason) {
                throw ValidationException::withMessages(['lost_reason_id' => ['Unknown lost reason.']]);
            }

            $lead->lost_reason_id = $reason->id;
            $lead->lost_note = $options['lost_note'] ?? null;
            $lead->lost_at = now();
            $lead->won_at = null;
        } elseif ($new === LeadStatus::Won) {
            $lead->won_at = now();
            $lead->lost_at = null;
            $lead->lost_reason_id = null;
            $lead->next_follow_up_at = null;

            if (filled($options['deal_value'] ?? null)) {
                $lead->deal_value_minor = (int) round((float) $options['deal_value'] * 100);
            }
        } else {
            $lead->won_at = null;
            $lead->lost_at = null;
            $lead->lost_reason_id = null;
            // A deal that is no longer won has no value: leaving it would keep it in the revenue a campaign is credited with.
            $lead->deal_value_minor = null;
        }

        if (in_array($new, [LeadStatus::Contacted, LeadStatus::Qualified, LeadStatus::Appointment], true)) {
            $lead->last_contact_at = now();
            $lead->first_contact_at ??= now();
        }

        // A booked appointment is the strongest form of "wants to visit": the stage records the fact the score reads.
        if ($new === LeadStatus::Appointment) {
            $lead->appointment_interest = true;
        }

        $this->scoring->apply($lead);
        $lead->qualification_status = $this->scoring->qualificationStatus($lead);

        // The lead row and its activity rows land together: the reports read the activities.
        DB::transaction(function () use ($lead, $new, $previous, $by, $reason, $options) {
            $lead->save();

            $this->activities->log($lead, ActivityType::StatusChanged, $by, null, [
                'from' => $previous?->value,
                'to' => $new->value,
            ], $options['decision_reason'] ?? null);

            if ($new === LeadStatus::Won) {
                $this->activities->log($lead, ActivityType::Won, $by);
            } elseif ($new === LeadStatus::Lost) {
                $this->activities->log($lead, ActivityType::Lost, $by, null, [
                    'reason' => $reason?->label,
                ]);
            } elseif ($new === LeadStatus::Appointment) {
                $this->activities->log($lead, ActivityType::AppointmentCreated, $by);
            }
        });

        // After the commit: a listener must read the finished lead, and must not be able to undo the change.
        $this->announcer->announce($lead, $previous, $by, ['via' => 'stage']);

        return $lead;
    }
}
