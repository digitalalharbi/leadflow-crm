<?php

namespace App\Domain\Inbox;

use App\Domain\Automation\Guardrails;
use App\Domain\Sla\BusinessHours;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\RunInboxAutoReply;
use App\Models\InboxAutoReply;
use App\Models\InboxAutoReplySetting;
use App\Models\InboxConversation;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\TenantSetting;
use App\Services\Email\EmailSender;
use App\Services\Whatsapp\WhatsappSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The two automatic answers of an inbox: the first reply to a new conversation, and the one sent when nobody is in.
 *
 * Nothing here talks to a provider. A reply is sent through the same channel services a rep uses, so the opt-out,
 * the rate limit and WhatsApp's 24-hour window (free text inside it, an approved template outside it) all hold.
 * Once per conversation and per kind; a person who has written to the customer ends it; quiet hours defer it.
 */
class AutoReplies
{
    public const FIRST_REPLY = 'first_reply';

    public const OUT_OF_HOURS = 'out_of_hours';

    public const KINDS = [self::FIRST_REPLY, self::OUT_OF_HOURS];

    public const CHANNELS = ['whatsapp', 'email'];

    public function __construct(private Guardrails $guardrails) {}

    /** The workspace's configuration, with every default filled in. @return array<string,mixed> */
    public function settings(): array
    {
        $row = InboxAutoReplySetting::query()->first();
        $rules = (array) ($row?->rules ?? []);

        $out = [];
        foreach (self::KINDS as $kind) {
            foreach (self::CHANNELS as $channel) {
                $rule = (array) ($rules[$kind][$channel] ?? []);
                $out[$kind][$channel] = [
                    'enabled' => (bool) ($rule['enabled'] ?? false),
                    'template_id' => isset($rule['template_id']) ? (int) $rule['template_id'] : null,
                ];
            }
        }

        return [
            'respect_quiet_hours' => $row?->respect_quiet_hours ?? true,
            'rules' => $out,
        ];
    }

    /** Called after a customer's message was stored. Never throws: an answer that cannot be planned must not lose the message. */
    public function onInbound(LeadMessage $inbound): void
    {
        try {
            $this->plan($inbound);
        } catch (\Throwable $e) {
            Log::warning('Inbox auto-reply could not be planned.', ['message' => $inbound->id, 'error' => $e->getMessage()]);
        }
    }

    private function plan(LeadMessage $inbound): void
    {
        if ($inbound->direction !== MessageDirection::Inbound) {
            return;
        }

        $channel = $inbound->channel instanceof MessageChannel ? $inbound->channel->value : (string) $inbound->channel;
        $lead = Lead::find($inbound->lead_id);

        if (! $lead || ! in_array($channel, self::CHANNELS, true)) {
            return;
        }

        $settings = $this->settings();

        // The one that fits: when nobody is in, that is what the customer needs to hear, not a generic hello.
        $kind = null;
        if ($settings['rules'][self::OUT_OF_HOURS][$channel]['enabled'] && ! $this->isOpen($settings, $inbound->created_at ?? now())) {
            $kind = self::OUT_OF_HOURS;
        } elseif ($settings['rules'][self::FIRST_REPLY][$channel]['enabled'] && $this->isFirstContact($lead, $channel)) {
            $kind = self::FIRST_REPLY;
        }

        if ($kind === null || ! $settings['rules'][$kind][$channel]['template_id']) {
            return;
        }

        // A person is already on it, or it was already answered in this conversation.
        if ($this->humanReplied($lead) || $this->alreadyAnswered($lead, $kind)) {
            return;
        }

        $at = now();

        if ($settings['respect_quiet_hours'] && ($until = $this->guardrails->quietUntil($lead))) {
            $at = $until;
        }

        $row = InboxAutoReply::query()->firstOrCreate(
            ['trigger_message_id' => $inbound->id, 'kind' => $kind],
            ['lead_id' => $lead->id, 'channel' => $channel, 'status' => InboxAutoReply::PENDING, 'run_at' => $at],
        );

        if ($row->wasRecentlyCreated) {
            RunInboxAutoReply::dispatch($row->id)->delay($at->isFuture() ? $at : null);
        }
    }

    /** Sends one planned reply, re-reading the world first: it may have been waiting for hours. */
    public function run(InboxAutoReply $row): void
    {
        if ($row->status !== InboxAutoReply::PENDING) {
            return;
        }

        $lead = Lead::find($row->lead_id);

        if (! $lead) {
            $row->resolve(InboxAutoReply::SKIPPED, 'العميل لم يعد موجودًا.');

            return;
        }

        // Early (a worker that ignored the delay): go back to waiting for its time.
        if ($row->run_at->isFuture()) {
            $this->again($row);

            return;
        }

        if ($this->humanReplied($lead, $row->trigger_message_id)) {
            $row->resolve(InboxAutoReply::STOPPED, 'ردّ أحد الفريق على العميل.');

            return;
        }

        $settings = $this->settings();
        $rule = $settings['rules'][$row->kind][$row->channel] ?? ['enabled' => false, 'template_id' => null];

        if (! $rule['enabled']) {
            $row->resolve(InboxAutoReply::SKIPPED, 'أُوقف الرد التلقائي.');

            return;
        }

        // Asked for while closed, answered at 08:00 after the quiet hours: by then the team is in, and "we are closed" would be false.
        if ($row->kind === self::OUT_OF_HOURS && $this->isOpen($settings, now())) {
            $row->resolve(InboxAutoReply::SKIPPED, 'الفريق متاح الآن.');

            return;
        }

        if ($settings['respect_quiet_hours'] && ($until = $this->guardrails->quietUntil($lead))) {
            $row->forceFill(['run_at' => $until])->save();
            $this->again($row);

            return;
        }

        $template = $rule['template_id'] ? MessageTemplate::query()->active()->where('channel', $row->channel)->find($rule['template_id']) : null;

        if (! $template) {
            $row->resolve(InboxAutoReply::SKIPPED, 'الرسالة المختارة غير متاحة.');

            return;
        }

        try {
            $message = $row->channel === 'whatsapp'
                ? app(WhatsappSender::class)->sendSaved($lead, $template, null, idempotencyKey: 'autoreply:'.$row->id)
                : app(EmailSender::class)->sendSaved($lead, $template, null, idempotencyKey: 'autoreply:'.$row->id);
        } catch (RuntimeException $e) {
            $row->resolve(InboxAutoReply::SKIPPED, $e->getMessage());

            return;
        }

        $row->resolve(
            $message->status === MessageStatus::Failed ? InboxAutoReply::SKIPPED : InboxAutoReply::SENT,
            $message->status === MessageStatus::Failed ? ($message->failure_reason ?: 'تعذّر الإرسال.') : null,
            $message->id,
        );
    }

    /**
     * Back on the queue for its time. Not on a synchronous queue, which ignores the delay and would run it again at
     * once, for ever: there the row stays pending and the sweep takes it when it is due.
     */
    private function again(InboxAutoReply $row): void
    {
        if (config('queue.default') !== 'sync') {
            RunInboxAutoReply::dispatch($row->id)->delay($row->run_at);
        }
    }

    /**
     * Whether the team is in at this moment: the workspace's own working hours, the same ones the response-time
     * clock uses. A workspace that has not said when it works is always open, so it never sends an out-of-hours reply.
     *
     * @param  array<string,mixed>  $settings
     */
    public function isOpen(array $settings, \DateTimeInterface $at): bool
    {
        return BusinessHours::for(TenantSetting::query()->first())->isOpenAt(Carbon::instance($at));
    }

    /** The conversation began now: nobody wrote before it, and no person of ours has written to this customer. */
    private function isFirstContact(Lead $lead, string $channel): bool
    {
        $since = $this->conversationStart($lead);

        $inbound = LeadMessage::query()->where('lead_id', $lead->id)->where('channel', $channel)
            ->where('direction', MessageDirection::Inbound->value)
            ->when($since, fn ($q) => $q->where('created_at', '>', $since))
            ->count();

        return $inbound === 1 && ! $this->humanReplied($lead);
    }

    /** A person of ours wrote to the customer — after the given message, or at all in this conversation. */
    private function humanReplied(Lead $lead, ?int $afterMessageId = null): bool
    {
        $since = $this->conversationStart($lead);

        return LeadMessage::query()->where('lead_id', $lead->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereNotNull('user_id')
            // A message that was taken back before it left is no reply.
            ->where(fn ($q) => $q->whereNull('failure_code')->orWhere('failure_code', '!=', 'cancelled'))
            ->when($afterMessageId, fn ($q) => $q->where('id', '>', $afterMessageId))
            ->when($since && ! $afterMessageId, fn ($q) => $q->where('created_at', '>', $since))
            ->exists();
    }

    /** Once per conversation and kind: a closed conversation that the customer reopens is a new one. */
    private function alreadyAnswered(Lead $lead, string $kind): bool
    {
        $since = $this->conversationStart($lead);

        return InboxAutoReply::query()->where('lead_id', $lead->id)->where('kind', $kind)
            ->whereIn('status', [InboxAutoReply::PENDING, InboxAutoReply::SENT])
            ->when($since, fn ($q) => $q->where('created_at', '>', $since))
            ->exists();
    }

    private function conversationStart(Lead $lead): ?Carbon
    {
        return InboxConversation::query()->where('lead_id', $lead->id)->value('closed_at');
    }
}
