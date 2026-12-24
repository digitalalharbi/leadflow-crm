<?php

namespace App\Domain\Messaging;

use App\Domain\Automation\Guardrails;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Support\Carbon;

/**
 * A send that comes due inside the workspace's quiet hours waits for the end of them.
 *
 * Only for sends that were timed ahead (a scheduled message, a campaign step). A person pressing send now is warned by
 * the preflight and never held. The message is not dropped and not copied: the same row moves to its new time and says
 * why (`context.deferred`), so the card can show "waiting for the morning" and a job delivered twice still sends once.
 */
class QuietHoursDeferral
{
    public const CODE = 'quiet_hours';

    public function __construct(private Guardrails $guardrails) {}

    /**
     * Moves the message to the end of the quiet window when it is due inside one.
     *
     * @return Carbon|null the new time, or null when the message may go now
     */
    public function deferIfQuiet(LeadMessage $message, Lead $lead): ?Carbon
    {
        if ($message->status !== MessageStatus::Pending || $message->scheduled_for === null || $message->attempts > 0) {
            return null;
        }

        $until = $this->guardrails->quietUntil($lead);

        if ($until === null) {
            return null;
        }

        $context = (array) $message->context;
        $first = $context['deferred']['from'] ?? $message->scheduled_for->toIso8601String();

        $message->forceFill([
            'scheduled_for' => $until,
            'context' => array_merge($context, ['deferred' => [
                'code' => self::CODE,
                'from' => $first,
                'until' => $until->toIso8601String(),
                'times' => (int) ($context['deferred']['times'] ?? 0) + 1,
            ]]),
        ])->save();

        return $until;
    }
}
