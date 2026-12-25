<?php

namespace App\Domain\Communications;

use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Models\LeadMessage;
use App\Models\User;

/**
 * What became of the messages one channel sent: accepted, delivered, read, answered. One query shape for WhatsApp and
 * email so the two boards read alike.
 *
 * Honest by construction: `accepted` means the provider took the message, not that a person got it. A stage nothing
 * ever reported (a provider with no delivery receipts) is `null`, never zero, and a message whose outcome is not known
 * is counted apart as `unknown`, never as failed or delivered. Link clicks are not messages and are not here.
 */
class ChannelFunnel
{
    public const CHANNELS = ['whatsapp', 'email'];

    /** @return array<string,mixed> */
    public function report(User $user, string $channel, int $days = 30): array
    {
        $since = now()->subDays($days);
        $channelValue = MessageChannel::from($channel)->value;

        $base = fn () => LeadMessage::query()
            ->where('channel', $channelValue)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereNotIn('provider', ['mock', 'log'])
            ->where('created_at', '>=', $since)
            ->whereHas('lead', fn ($lead) => $lead->visibleTo($user));

        $row = (clone $base())->selectRaw(
            'count(*) as total,
             count(*) filter (where status = ?) as failed,
             count(*) filter (where status = ? ) as pending,
             count(*) filter (where status <> ? and status <> ?) as accepted,
             count(*) filter (where status in (?, ?) or delivered_at is not null) as delivered,
             count(*) filter (where status = ? or read_at is not null) as read,
             count(*) filter (where unknown_outcome_at is not null and status = ?) as unknown',
            [
                MessageStatus::Failed->value, MessageStatus::Pending->value,
                MessageStatus::Pending->value, MessageStatus::Failed->value,
                MessageStatus::Delivered->value, MessageStatus::Read->value,
                MessageStatus::Read->value, MessageStatus::Pending->value,
            ]
        )->first();

        $accepted = (int) $row->accepted;
        $delivered = (int) $row->delivered;
        $read = (int) $row->read;
        // A receipt that never arrives for any message means the provider does not send them: unknown, not zero.
        $reports = $delivered > 0 || $read > 0;

        $people = (clone $base())->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Failed->value]);
        $reached = (clone $people)->distinct()->count('lead_id');
        $answered = (clone $people)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('lead_messages as r')
                ->whereColumn('r.lead_id', 'lead_messages.lead_id')
                ->whereColumn('r.tenant_id', 'lead_messages.tenant_id')
                ->where('r.channel', $channelValue)
                ->where('r.direction', MessageDirection::Inbound->value)
                ->whereColumn('r.created_at', '>', 'lead_messages.created_at'))
            ->distinct()->count('lead_id');

        return [
            'channel' => $channel,
            'days' => $days,
            'total' => (int) $row->total,
            'stages' => [
                'accepted' => $accepted,
                'delivered' => $reports ? $delivered : null,
                'read' => $reports ? $read : null,
                'answered' => $answered,
            ],
            'people' => ['reached' => $reached, 'answered' => $answered],
            'failed' => (int) $row->failed,
            'pending' => (int) $row->pending,
            'unknown' => (int) $row->unknown,
        ];
    }
}
