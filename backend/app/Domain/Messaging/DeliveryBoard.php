<?php

namespace App\Domain\Messaging;

use App\Models\Integration;
use App\Models\Lead;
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
        $ownMail = app(EmailManager::class)->ownsSender();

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
        $measurable = $this->repliesMeasurable($channel);

        // What this channel can ever tell us. WhatsApp reports delivery and reading; email reports neither as a
        // receipt (opens come from a pixel and are only an indication).
        $signals = $channel === 'whatsapp'
            ? ['delivered' => $total > 0, 'read' => $total > 0]
            : ['delivered' => false, 'read' => $total > 0];

        $bounced = (clone $real)->where('status', 'failed')->where('failure_code', 'bounced')->count();
        $optedOut = $this->optedOut($channel, $from, $viewer);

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
            // A reply that was seen is always shown. "0" appears only where a reply could have been seen; where nothing
            // could carry one back (no inbound address, no connected mailbox) the figure is absent and says why.
            'replied' => $total > 0 && ((int) $counts->replied > 0 || $measurable) ? (int) $counts->replied : null,
            'replies_measurable' => $measurable,
            'replies_blocker' => $measurable ? null : ($channel === 'email' ? 'no_inbound_address' : 'channel_not_connected'),
            'failed' => (int) $counts->failed,
            // Only email can bounce. A dash where the channel has no such signal, never a zero.
            'bounced' => $channel === 'email' ? $bounced : null,
            'opted_out' => $optedOut,
            'pending' => (int) $counts->pending,
            'simulated' => $simulated,
            'signals' => $signals,
            'failures' => $failed,
        ];
    }

    /**
     * Whether a customer's answer on this channel can come back to the product at all. Email: an inbound address
     * (services.email_inbound.domain), a connected mailbox, or an answer already recorded. WhatsApp: a connected
     * WhatsApp integration, or an answer already recorded. Never a guess from the numbers.
     */
    public function repliesMeasurable(string $channel): bool
    {
        return $this->measurable[$channel] ??= $this->measureReplies($channel);
    }

    /** @var array<string,bool> */
    private array $measurable = [];

    private function measureReplies(string $channel): bool
    {
        $seen = LeadMessage::query()->where('channel', $channel)->where('direction', 'inbound')->exists();
        if ($seen) {
            return true;
        }

        if ($channel === 'email' && filled(config('services.email_inbound.domain'))) {
            return true;
        }

        $providers = $channel === 'email' ? ['gmail', 'outlook'] : ['whatsapp'];

        return Integration::query()->whereIn('provider', $providers)->where('status', Integration::CONNECTED)->exists();
    }

    /** Customers who asked to stop on this channel inside the window, among the leads the viewer may see. */
    private function optedOut(string $channel, Carbon $from, ?User $viewer): int
    {
        return $this->optedOutLeads($channel, $from, $viewer)->count();
    }

    private function optedOutLeads(string $channel, Carbon $from, ?User $viewer): Builder
    {
        $column = $channel === 'whatsapp' ? 'whatsapp_opt_out_at' : 'email_opt_out_at';

        return Lead::query()->where($column, '>=', $from)
            ->when($viewer && (! $viewer->seesAllLeads() || $viewer->isProjectScoped()), fn ($q) => $q->visibleTo($viewer));
    }

    /**
     * The leads behind one number of the board: those whose message failed for a reason group, or who opted out.
     * Inside the workspace by the model scope and inside what the viewer may see.
     *
     * @return list<array{id:string,name:?string,at:?string,reason:?string}>
     */
    public function leads(int $days, string $channel, string $group, ?User $viewer = null, int $limit = 50): array
    {
        $from = now()->subDays($days);

        if ($group === 'opt_out') {
            $column = $channel === 'whatsapp' ? 'whatsapp_opt_out_at' : 'email_opt_out_at';

            return $this->optedOutLeads($channel, $from, $viewer)->orderByDesc($column)->limit($limit)->get(['uuid', 'full_name', $column])
                ->map(fn (Lead $l) => ['id' => $l->uuid, 'name' => $l->full_name, 'at' => $l->{$column}?->toIso8601String(), 'reason' => null])->all();
        }

        $rows = $this->real($channel, $from, $viewer)->where('status', 'failed')
            ->whereRaw(FailureReasons::sqlCase(['failure_code', 'failure_reason']).' = ?', [$group])
            ->with('lead:id,uuid,full_name')->orderByDesc('failed_at')->limit($limit * 3)->get();

        return $rows->filter(fn (LeadMessage $m) => $m->lead !== null)->unique('lead_id')->take($limit)
            ->map(fn (LeadMessage $m) => ['id' => $m->lead->uuid, 'name' => $m->lead->full_name, 'at' => $m->failed_at?->toIso8601String(), 'reason' => $m->failure_reason ? mb_substr($m->failure_reason, 0, 140) : null])
            ->values()->all();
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
                'replied' => (int) $row->replied > 0 || $this->repliesMeasurable($whatsapp ? 'whatsapp' : 'email') ? (int) $row->replied : null,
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
