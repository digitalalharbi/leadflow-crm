<?php

namespace App\Domain\Mail;

use App\Domain\Automation\Recovery;
use App\Domain\Privacy\SuppressionList;
use App\Enums\ActivityType;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Models\EmailDelivery;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Leads\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Support\Str;

/**
 * What an email that could not be delivered does to the lead it was sent to, wherever the news came from: a provider's
 * webhook or a bounce read from the mailbox. The address is marked dead so nothing automatic is sent to it again, and
 * the journey moves on (the same message on WhatsApp, otherwise a person).
 */
class BounceRecorder
{
    public function __construct(private readonly TenantContext $context, private readonly ActivityLogger $activities) {}

    public function markDelivery(?string $email, string $type): void
    {
        $email = mb_strtolower(trim((string) $email));

        if ($email === '') {
            return;
        }

        EmailDelivery::withoutGlobalScopes()->where('to_email', $email)->where('status', EmailDelivery::SENT)->where('updated_at', '>=', now()->subDays(3))
            ->latest('id')->first()?->forceFill(['status' => $type === 'delivered' ? EmailDelivery::DELIVERED : EmailDelivery::BOUNCED])->save();
    }

    /** @return string 'bounces' when a lead was found and stopped, otherwise 'unmatched' */
    public function record(string $email, string $reason = ''): string
    {
        $email = mb_strtolower(trim($email));

        if ($email === '') {
            return 'unmatched';
        }

        // The most recent email we sent to that address — the one that bounced.
        $message = LeadMessage::withoutGlobalScopes()
            ->where('channel', MessageChannel::Email->value)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereIn('lead_id', Lead::withoutGlobalScopes()->whereRaw('lower(email) = ?', [$email])->select('id'))
            ->latest('id')
            ->first();

        if (! $message) {
            return 'unmatched';
        }

        $lead = Lead::withoutGlobalScopes()->find($message->lead_id);

        return $this->context->withTenant($lead->tenant, fn () => $this->apply($lead, $message, $reason, true));
    }

    /**
     * A bounce read out of one workspace's own connected mailbox: found and recorded inside that workspace only.
     *
     * The notice names the original message when the provider kept its headers; otherwise it is the latest email this
     * workspace sent that address through that mailbox. Nothing is sent again, by any channel: the address is marked
     * and the lead is left for a person.
     *
     * Must run inside the workspace's context. The queries are tenant-scoped on purpose: that is the isolation.
     *
     * @param  list<string>  $messageIds  Message-IDs found in the notice
     * @return 'bounces'|'duplicate'|'unmatched'
     */
    public function recordInWorkspace(string $email, string $reason, array $messageIds, ?int $mailboxId): string
    {
        $email = mb_strtolower(trim($email));

        if ($email === '') {
            return 'unmatched';
        }

        $sent = fn () => LeadMessage::query()
            ->where('channel', MessageChannel::Email->value)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereIn('lead_id', Lead::query()->whereRaw('lower(email) = ?', [$email])->select('id'));

        $message = $messageIds === [] ? null : $sent()->whereIn('provider_message_id', $messageIds)->latest('id')->first();

        // Without the original, only mail this mailbox sent to that address in the last week can be what bounced.
        $message ??= $sent()->whereIn('status', [MessageStatus::Sent->value, MessageStatus::Delivered->value, MessageStatus::Read->value, MessageStatus::Failed->value])
            ->where('created_at', '>=', now()->subDays(7))
            ->when($mailboxId !== null, fn ($q) => $q->where('context->mailbox_id', $mailboxId))
            ->latest('id')->first();

        if (! $message) {
            return 'unmatched';
        }

        if ($message->failure_code === 'bounced') {
            return 'duplicate';
        }

        $lead = Lead::find($message->lead_id);

        return $lead ? $this->apply($lead, $message, $reason, false) : 'unmatched';
    }

    private function apply(Lead $lead, LeadMessage $message, string $reason, bool $recover): string
    {
        $message->forceFill([
            'status' => MessageStatus::Failed,
            'failed_at' => now(),
            'failure_code' => 'bounced',
            'failure_reason' => Str::limit($reason !== '' ? $reason : 'Bounced', 250, ''),
        ])->save();

        $lead->forceFill(['email_bounced_at' => now()])->saveQuietly();

        if ($lead->email) {
            app(SuppressionList::class)->add($lead->tenant_id, 'email', $lead->email, 'bounced', null, Str::limit($reason, 200, ''));
        }
        $this->activities->log($lead, ActivityType::EmailBounced, null, Str::limit($reason, 140));

        // An automated email that bounced: the same message on WhatsApp, else a person. Not for a bounce read from a
        // workspace's own mailbox: that one is only recorded.
        if ($recover) {
            app(Recovery::class)->afterDeliveryFailure($message->refresh());
        }

        return 'bounces';
    }
}
