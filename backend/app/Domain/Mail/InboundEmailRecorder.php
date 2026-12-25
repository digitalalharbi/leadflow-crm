<?php

namespace App\Domain\Mail;

use App\Domain\Notifications\ImportantAlerts;
use App\Enums\ActivityType;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Events\LeadReplied;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadScoringService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * A customer's email, written into the lead's conversation.
 *
 * One place for what a reply does, whichever way it arrived — a mail provider's inbound webhook or the workspace's own
 * connected mailbox: the message is saved once (the provider's id is the key, so a retry or an overlapping sync is
 * the same message), the lead's clocks move, the score follows, and the journey stops waiting for an answer.
 *
 * Must be called inside the lead's workspace context: every query here is tenant-scoped on purpose.
 */
class InboundEmailRecorder
{
    public function __construct(private readonly ActivityLogger $activities, private readonly LeadScoringService $scoring) {}

    /** @return 'recorded'|'duplicate' */
    public function record(Lead $lead, string $provider, ?string $providerMessageId, string $subject, string $body, ?int $mailboxId = null): string
    {
        $messageId = $providerMessageId !== null ? (trim($providerMessageId, '<> ') ?: null) : null;

        // Providers retry and syncs overlap; the same message twice is one message.
        if ($messageId !== null && LeadMessage::where('provider_message_id', $messageId)
            ->where(fn ($q) => $q->where('lead_id', $lead->id)->orWhere('provider', $provider))->exists()) {
            return 'duplicate';
        }

        $last = LeadMessage::where('lead_id', $lead->id)->latest('id')->value('direction');
        $isReply = $last === null || $last === MessageDirection::Outbound->value || $last === MessageDirection::Outbound;

        try {
            LeadMessage::create([
                'lead_id' => $lead->id,
                'direction' => MessageDirection::Inbound,
                'channel' => MessageChannel::Email,
                'provider' => $provider,
                'provider_message_id' => $messageId,
                'message_type' => 'text',
                'subject' => Str::limit(trim($subject), 250, ''),
                'body' => Str::limit(trim($body), 10000, ''),
                'status' => MessageStatus::Received,
                // Which connected mailbox it was read from, so the thread and the health strip can say so.
                'context' => $mailboxId !== null ? ['mailbox_id' => $mailboxId] : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two workers read the same message at once: the index decided, and the other one already wrote it.
            return 'duplicate';
        }

        // The first answer is the response the dashboards count, and a customer who writes first has also made first contact
        // (as a WhatsApp reply does): stamped once, never re-stamped, or the response-time report means nothing.
        $lead->first_response_at ??= now();
        $lead->first_contact_at ??= now();
        $lead->last_contact_at = now();
        $this->scoring->apply($lead);
        $lead->saveQuietly();

        $this->activities->log($lead, ActivityType::EmailReceived, null, Str::limit($subject, 140));

        if ($isReply) {
            $lead->stopWaitingForReply();
            LeadReplied::dispatch($lead, null, ['channel' => 'email']);
            ImportantAlerts::customerReplied($lead, 'email');
        }

        return 'recorded';
    }
}
