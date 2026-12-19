<?php

namespace App\Domain\Messaging;

use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Email\EmailManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What became of the messages a workspace sent: sent, delivered, read, replied, failed — per channel and per saved
 * message — and, for what failed, why and whose move it is.
 *
 * Every figure is read from the messages themselves, inside the workspace (the model's tenant scope) and inside what
 * the viewer may see of its leads. A signal the provider never gives is `null`, not zero: an email has no delivery
 * receipt, and a number that cannot be measured is shown as unknown rather than as a failure.
 *
 * Messages written by a demo provider ("mock") never reached anyone and are counted apart, never as results.
 */
class DeliveryBoard
{
    /** A reply counts when it follows within this many days. */
    public const REPLY_DAYS = 7;

    private const SIMULATED = ['mock', 'log'];

    /** @return array<string,mixed> */
    public function summary(int $days, ?User $viewer = null, ?string $channel = null): array
    {
        $from = now()->subDays($days);
        $ownMail = app(EmailManager::class)->provider() === 'smtp';

        $channels = [];

        foreach (array_filter([$channel], fn ($c) => $c !== null) ?: ['whatsapp', 'email'] as $name) {
            $channels[$name] = $this->channel($name, $from, $viewer, $ownMail);
        }

        return [
            'days' => $days,
            'channels' => $channels,
            'templates' => $this->templates($from, $viewer, $channel),
            'reply_days' => self::REPLY_DAYS,
        ];
    }

    /** @return array<string,mixed> */
    private function channel(string $channel, Carbon $from, ?User $viewer, bool $ownMail): array
    {
        $real = $this->real($channel, $from, $viewer);
        $counts = (clone $real)->selectRaw(self::counts())->first();
        $simulated = $this->base($channel, $from, $viewer)->whereIn('provider', self::SIMULATED)->count();
        $total = (int) $counts->total;

        // What this channel can ever tell us. WhatsApp reports delivery and reading; email reports neither as a
        // receipt (opens come from a pixel and are only an indication).
        $signals = $channel === 'whatsapp'
            ? ['delivered' => $total > 0, 'read' => $total > 0]
            : ['delivered' => false, 'read' => $total > 0];

        $failed = (clone $real)->where('status', 'failed')
            ->selectRaw(FailureReasons::sqlCase(['failure_code', 'failure_reason']).' as reason, count(*) as total, max(failed_at) as last_at')
            ->groupBy('reason')->orderByDesc('total')->get()
            ->map(fn ($row) => [
                'group' => $row->reason,
                'kind' => FailureReasons::kindOf($row->reason),
                'actor' => FailureReasons::actorOf($row->reason, $ownMail),
                'count' => (int) $row->total,
                'last_at' => $row->last_at ? Carbon::parse($row->last_at)->toIso8601String() : null,
            ])->values()->all();

        return [
            'total' => $total,
            'sent' => (int) $counts->sent,
            'delivered' => $signals['delivered'] ? (int) $counts->delivered : null,
            'read' => $signals['read'] ? (int) $counts->read : null,
            'replied' => $total > 0 ? (int) $counts->replied : null,
            'failed' => (int) $counts->failed,
            'pending' => (int) $counts->pending,
            'simulated' => $simulated,
            'signals' => $signals,
            'failures' => $failed,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function templates(Carbon $from, ?User $viewer, ?string $channel): array
    {
        $rows = $this->base($channel, $from, $viewer)
            ->whereNotIn('provider', self::SIMULATED)
            ->whereNotNull('message_template_id')
            ->selectRaw('message_template_id, '.self::counts())
            ->groupBy('message_template_id')->orderByDesc('total')->limit(50)->get();

        $names = MessageTemplate::query()->whereIn('id', $rows->pluck('message_template_id'))->get(['id', 'uuid', 'name', 'channel'])->keyBy('id');

        return $rows->filter(fn ($row) => $names->has($row->message_template_id))->map(function ($row) use ($names) {
            $template = $names[$row->message_template_id];
            $whatsapp = ($template->channel?->value ?? $template->channel) === 'whatsapp';

            return [
                'id' => $template->uuid,
                'name' => $template->name,
                'channel' => $template->channel?->value ?? $template->channel,
                'total' => (int) $row->total,
                'sent' => (int) $row->sent,
                'delivered' => $whatsapp ? (int) $row->delivered : null,
                'read' => (int) $row->read,
                'replied' => (int) $row->replied,
                'failed' => (int) $row->failed,
            ];
        })->values()->all();
    }

    /** Outbound messages in the window, visible to the viewer, inside the workspace (global scope). */
    private function base(?string $channel, Carbon $from, ?User $viewer): Builder
    {
        return LeadMessage::query()
            ->outbound()
            ->when($channel, fn ($q) => $q->where('channel', $channel))
            ->where('created_at', '>=', $from)
            // A step still waiting for its time is not a result yet.
            ->where(fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', now()))
            ->when($viewer && (! $viewer->seesAllLeads() || $viewer->isProjectScoped()), fn ($q) => $q->whereHas('lead', fn ($l) => $l->visibleTo($viewer)));
    }

    private function real(string $channel, Carbon $from, ?User $viewer): Builder
    {
        return $this->base($channel, $from, $viewer)->whereNotIn('provider', self::SIMULATED);
    }

    private static function counts(): string
    {
        $days = self::REPLY_DAYS;
        $replied = "EXISTS (SELECT 1 FROM lead_messages r WHERE r.tenant_id = lead_messages.tenant_id AND r.lead_id = lead_messages.lead_id AND r.channel = lead_messages.channel AND r.direction = 'inbound' AND r.created_at > lead_messages.sent_at AND r.created_at <= lead_messages.sent_at + interval '$days days')";

        return implode(', ', [
            'count(*) as total',
            'count(*) filter (where sent_at is not null) as sent',
            "count(*) filter (where delivered_at is not null or status in ('delivered','read')) as delivered",
            "count(*) filter (where read_at is not null or status = 'read') as \"read\"",
            "count(*) filter (where sent_at is not null and $replied) as replied",
            "count(*) filter (where status = 'failed') as failed",
            "count(*) filter (where status = 'pending') as pending",
        ]);
    }
}
