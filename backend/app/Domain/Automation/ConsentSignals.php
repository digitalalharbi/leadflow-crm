<?php

namespace App\Domain\Automation;

use App\Events\LeadSignal;
use App\Models\Lead;
use App\Models\User;

/**
 * "This customer no longer agrees to be contacted" — said once, to everything that must stop.
 *
 * The opt-out writes are quiet saves in five places (a STOP reply, the unsubscribe link, a rep's toggle, the
 * suppression list); none of them told the rules engine, so a follow-up sequence kept its next step. This is the
 * one call each of them makes after the write: the follow-up plan re-lays or ends, and the `lead.consent_revoked`
 * trigger fires for any rule (and the follow-up sequences, which stop on it). Never throws: the opt-out itself is
 * already stored, and a failure here must not undo or hide it.
 */
final class ConsentSignals
{
    public static function revoked(Lead $lead, string $channel, ?User $actor = null): void
    {
        try {
            app(FollowUpPlanner::class)->contactChanged($lead->fresh() ?? $lead);
            LeadSignal::dispatch($lead->fresh() ?? $lead, 'lead.consent_revoked', ['channel' => $channel], $actor);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
