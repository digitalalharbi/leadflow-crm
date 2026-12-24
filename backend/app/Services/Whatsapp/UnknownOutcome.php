<?php

namespace App\Services\Whatsapp;

use App\Domain\Notifications\ImportantAlerts;
use App\Enums\MessageStatus;
use App\Models\LeadMessage;
use App\Models\WhatsappManualReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A message the provider may or may not have accepted.
 *
 * The call timed out, the connection was cut after the request left, or the provider answered "ok" without an id.
 * Meta may have taken it, so sending again could put the same message in front of the customer twice, and handing it to
 * another channel is the same mistake with a different name. So it is neither: it stays pending with the reason written
 * on it, and a review row asks a person to look at the provider's own record.
 *
 * No provider Mohtam talks to can be asked "did you get message reference X?" (WSLA's `message-status` takes the
 * provider's message id, which an unknown outcome by definition does not have), so reconciliation by reference is not
 * attempted: `WhatsappProviderRegistry` carries it as a capability and it is `no` for every provider today.
 */
final class UnknownOutcome
{
    /** @param array<string,mixed> $payload */
    public static function record(LeadMessage $message, string $reason, array $payload = [], string $why = WhatsappManualReview::UNKNOWN_OUTCOME): WhatsappManualReview
    {
        $review = DB::transaction(function () use ($message, $reason, $payload, $why) {
            $message->forceFill([
                // Pending on purpose: neither sent nor failed. Nothing sweeps or retries a message with `unknown_outcome_at`.
                'status' => MessageStatus::Pending,
                'claimed_at' => null,
                'unknown_outcome_at' => now(),
                'failure_code' => SendFailure::UNKNOWN_OUTCOME,
                'failure_reason' => Str::limit($reason, 400, ''),
                'provider_payload' => $payload ?: null,
            ])->save();

            return WhatsappManualReview::query()->firstOrCreate(
                ['lead_message_id' => $message->id],
                [
                    'integration_id' => $message->integration_id,
                    'log_reference' => $message->log_reference,
                    'reason' => $why,
                    'status' => WhatsappManualReview::OPEN,
                ],
            );
        });

        $open = WhatsappManualReview::query()->where('status', WhatsappManualReview::OPEN)->count();
        rescue(fn () => ImportantAlerts::deliveryFailing((int) $message->tenant_id, 'whatsapp', 'provider_error', $open));

        return $review;
    }

    /**
     * A person's verdict after looking at the provider's record.
     *
     * "It left": the message is marked sent (no provider id, so no delivery follow-up) and is never sent again.
     * "It did not": the message is marked failed with a plain reason, which is what lets a person send it again.
     */
    public static function resolve(WhatsappManualReview $review, bool $sent, ?int $userId): WhatsappManualReview
    {
        return DB::transaction(function () use ($review, $sent, $userId) {
            $message = LeadMessage::query()->findOrFail($review->lead_message_id);

            if ($sent) {
                $message->forceFill(['status' => MessageStatus::Sent, 'sent_at' => $message->sent_at ?? now(), 'failure_code' => null, 'failure_reason' => null])->save();
            } else {
                $message->forceFill(['status' => MessageStatus::Failed, 'failed_at' => now(), 'failure_code' => 'not_sent_confirmed', 'failure_reason' => 'A person confirmed from the provider that this message was not sent.'])->save();
            }

            $review->forceFill([
                'status' => $sent ? WhatsappManualReview::RESOLVED_SENT : WhatsappManualReview::RESOLVED_NOT_SENT,
                'resolved_by' => $userId,
                'resolved_at' => now(),
            ])->save();

            return $review;
        });
    }
}
