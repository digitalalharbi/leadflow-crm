<?php

namespace App\Domain\Leads;

use App\Enums\ActivityType;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;

/**
 * What counts as a person trying to reach a lead, and what counts as having reached them.
 *
 * Three rules, written once because every contact number in the product depends on them:
 *
 *   1. Only a person attempts. An activity logged with no actor is a rule or the system: an automatic message is
 *      never an attempt and never a reach, however many were sent.
 *   2. An attempt is not a reach. A tap on "call" or "WhatsApp" is an attempt whose outcome is still unknown
 *      (`pending`); it becomes a reach only when somebody says the customer answered, or the customer writes back
 *      after a person had tried.
 *   3. A reach implies an attempt.
 *
 * `first_attempt_at` and `first_reached_at` on the lead are these two clocks. They are set once, never moved
 * backwards, and with a conditional UPDATE so two concurrent logs cannot disagree about which came first.
 */
final class ContactAttempts
{
    public const OUTCOMES = ['reached', 'no_answer', 'wrong_number', 'busy', 'callback', 'declined', 'pending'];

    /** Activities that are a person's attempt to reach the customer. */
    private const ATTEMPT_TYPES = [
        ActivityType::Called, ActivityType::NoAnswer, ActivityType::Contacted,
        ActivityType::WhatsappClicked, ActivityType::WhatsappSent, ActivityType::EmailSent,
    ];

    /** An inbound message: the customer spoke. */
    private const INBOUND_TYPES = [ActivityType::WhatsappReceived, ActivityType::EmailReceived];

    public static function isAttempt(ActivityType $type, ?User $actor, array $meta = []): bool
    {
        return $actor !== null
            && empty($meta['automated'])
            && (in_array($type, self::ATTEMPT_TYPES, true)
                || ($meta['outcome'] ?? null) === 'invalid'
                // The work queue's outcome button says what came of the attempt even when the activity is a stage word.
                || in_array($meta['attempt_outcome'] ?? null, self::OUTCOMES, true));
    }

    /**
     * What an attempt came to. An explicit `attempt_outcome` in the meta wins; otherwise it follows from the
     * activity: a "no answer" is that, a recorded conversation is a reach, and a tap is still pending.
     */
    public static function outcomeFor(ActivityType $type, array $meta = []): string
    {
        $explicit = $meta['attempt_outcome'] ?? null;

        if (is_string($explicit) && in_array($explicit, self::OUTCOMES, true)) {
            return $explicit;
        }

        return match (true) {
            $type === ActivityType::NoAnswer => 'no_answer',
            $type === ActivityType::Contacted => 'reached',
            ($meta['outcome'] ?? null) === 'invalid' => 'wrong_number',
            default => 'pending',
        };
    }

    /** Stamps the clocks for one new activity. Returns the outcome stored on the activity, or null for a non-attempt. */
    public static function observe(Lead $lead, ActivityType $type, ?User $actor, array $meta, LeadActivity $activity): ?string
    {
        $now = now();

        // The customer wrote back after a person had tried: that is a reach, evidenced by them rather than claimed by us.
        if (in_array($type, self::INBOUND_TYPES, true)) {
            if ($lead->first_attempt_at !== null && $lead->first_reached_at === null) {
                self::stamp($lead, ['first_reached_at' => $now]);
            }

            return null;
        }

        if (! self::isAttempt($type, $actor, $meta)) {
            return null;
        }

        $outcome = self::outcomeFor($type, $meta);
        $activity->forceFill(['attempt_outcome' => $outcome])->saveQuietly();

        self::stamp($lead, ['first_attempt_at' => $now] + ($outcome === 'reached' ? ['first_reached_at' => $now] : []));

        return $outcome;
    }

    /** A person recorded that the customer picked up. Used by the call record, which is not an activity of its own. */
    public static function markReached(Lead $lead, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }

        self::stamp($lead, ['first_reached_at' => now()]);
    }

    /**
     * Sets each clock only while it is still empty, in the database and then on the model, so a stale instance
     * cannot overwrite the earlier moment and a later `save()` does not write the old null back.
     *
     * @param  array<string,\DateTimeInterface>  $columns
     */
    private static function stamp(Lead $lead, array $columns): void
    {
        foreach ($columns as $column => $moment) {
            $changed = Lead::withoutGlobalScopes()->whereKey($lead->id)->whereNull($column)->update([$column => $moment]);

            if ($changed) {
                $lead->setAttribute($column, $moment);
                $lead->syncOriginalAttribute($column);
            }
        }

        // A reach is an attempt: never the other way round.
        if (isset($columns['first_reached_at']) && $lead->first_attempt_at === null) {
            self::stamp($lead, ['first_attempt_at' => $columns['first_reached_at']]);
        }
    }
}
