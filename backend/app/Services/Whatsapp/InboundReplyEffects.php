<?php

namespace App\Services\Whatsapp;

use App\Domain\Automation\ConsentSignals;
use App\Domain\Inbox\AutoReplies;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Privacy\SuppressionList;
use App\Enums\ActivityType;
use App\Events\LeadReplied;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadScoringService;
use Illuminate\Support\Str;

/**
 * What a customer's WhatsApp message does to the person it was matched to, whichever provider carried it: consent, the score,
 * a STOP request, the one reply event, the staff alert and the planned auto-reply.
 *
 * Shared by the Meta Cloud processor and the WSLA pipeline so the two cannot drift: "a reply" means the same thing on both.
 */
class InboundReplyEffects
{
    public function __construct(private ActivityLogger $activities, private LeadScoringService $scoring) {}

    public function apply(Lead $lead, LeadMessage $inbound, ?string $body, bool $isReply): void
    {
        /*
         * A reply is consent in the plainest sense, and it is also the
         * engagement signal the score depends on. Both are recorded the
         * first time only — re-stamping them on every reply would make the
         * response-time report meaningless.
         */
        $lead->first_response_at ??= now();
        $lead->whatsapp_opt_in_at ??= now();
        $lead->last_contact_at = now();
        $lead->first_contact_at ??= now();

        $before = $lead->score;
        $this->scoring->apply($lead);
        $lead->saveQuietly();

        $this->activities->log($lead, ActivityType::WhatsappReceived, null, Str::limit($body ?? '', 140));

        // "إيقاف" / "STOP" on its own: no more automated messages to this number, from any lead that carries it.
        if ($lead->whatsapp_opt_out_at === null && app(SuppressionList::class)->isStopMessage($body)) {
            $lead->forceFill(['whatsapp_opt_out_at' => now()])->saveQuietly();
            app(SuppressionList::class)->add($lead->tenant_id, 'phone', (string) ($lead->phone_normalized ?? $lead->phone), 'opt_out', null, 'whatsapp');
            $this->activities->log($lead, ActivityType::WhatsappOptedOut, null, 'طلب إيقاف الرسائل عبر واتساب');
            ConsentSignals::revoked($lead, 'whatsapp');
        }

        if ($isReply) {
            $lead->stopWaitingForReply();
            LeadReplied::dispatch($lead, null, ['channel' => 'whatsapp']);
            ImportantAlerts::customerReplied($lead, 'whatsapp');
        }

        if ($before !== $lead->score) {
            $this->activities->log($lead, ActivityType::ScoreChanged, null, null, [
                'from' => $before,
                'to' => $lead->score,
                'reason' => 'whatsapp_reply',
            ]);
        }

        // The first-reply and out-of-hours answers: planned here, sent by the queue through the same sender a rep uses.
        app(AutoReplies::class)->onInbound($inbound);
    }
}
