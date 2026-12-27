<?php

namespace App\Domain\Messaging;

use App\Domain\Automation\ActionLog;
use App\Domain\Automation\TemplatePicker;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\MessageDirection;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Whatsapp\TemplateRenderer;

/**
 * A reply, drafted from the workspace's own saved messages, and held for a person's approval.
 *
 * No model is involved and nothing leaves the system: the text is a saved template, filled by {@see TemplateRenderer}
 * (a placeholder it cannot fill is removed, never sent, and the draft says which ones were dropped). The draft is one
 * row waiting in the automation history, exactly like an assistant's proposal: it is sent only when a person with the
 * right to approve says yes there, through the same executor and guardrails as any step, which refuse an opted-out,
 * bounced or unreachable customer again at send time. Nothing here sends.
 *
 * The channel is the customer's own: the one they last wrote on, otherwise WhatsApp when it is allowed, otherwise email.
 * A customer who asked not to be written to on a channel gets no draft on it.
 */
final class ReplyDrafts
{
    public function __construct(private TemplatePicker $picker, private TemplateRenderer $renderer, private AuditLogger $audit) {}

    /**
     * @return array{status:string,reason:?string,channel:?string,template:?array{id:string,name:string,purpose:?string},preview:?string,dropped:list<string>,id:?string,waiting_for_approval:bool}
     */
    public function draft(Lead $lead, User $by): array
    {
        $channel = $this->channel($lead);

        if ($channel === null) {
            return $this->none('unreachable');
        }

        $template = null;

        foreach ($this->purposes($lead) as $purpose) {
            $template = $this->picker->pick($lead, $channel, $purpose);

            if ($template !== null) {
                break;
            }
        }

        if ($template === null) {
            return $this->none('no_template', $channel);
        }

        $subjectless = trim((string) $template->body);
        $dropped = array_values($this->renderer->dropped($subjectless, $lead, $by));
        $preview = $this->renderer->render($subjectless, $lead, $by);

        if ($preview === '' || str_contains($preview, '{{')) {
            return $this->none('empty_after_filling', $channel);
        }

        $existing = AutomationActionLog::query()->where('lead_id', $lead->id)->where('mode', AutomationRule::MODE_RECOMMEND)->whereNull('decided_at')
            ->where('trigger', 'reply_draft')->where('action->template_uuid', $template->uuid)->first();

        $entry = $existing ?? app(ActionLog::class)->record(
            $lead, null, 'reply_draft',
            ['type' => "send_{$channel}", 'template_uuid' => $template->uuid, 'rule_name' => 'مسودة رد'],
            AutomationActionLog::NEEDS_HUMAN,
            ['description' => "مسودة رد — تنتظر موافقتك: إرسال «{$template->name}»"],
            AutomationRule::MODE_RECOMMEND,
        );

        if ($existing === null) {
            ImportantAlerts::messageNeedsApproval($lead, $channel, $by->name);
            $this->audit->log('reply.drafted', $by, $lead, ['template' => $template->name, 'channel' => $channel]);
        }

        return [
            'status' => 'drafted', 'reason' => null, 'channel' => $channel,
            'template' => ['id' => $template->uuid, 'name' => $template->name, 'purpose' => $template->purpose],
            'preview' => $preview, 'dropped' => $dropped, 'id' => $entry?->uuid, 'waiting_for_approval' => true,
        ];
    }

    /** The channel to answer on, or null when the customer cannot be written to at all. */
    public function channel(Lead $lead): ?string
    {
        $allowed = array_values(array_filter([
            $lead->acceptsWhatsapp() && filled($lead->phone_normalized) ? 'whatsapp' : null,
            $lead->acceptsEmail() ? 'email' : null,
        ]));

        if ($allowed === []) {
            return null;
        }

        $last = LeadMessage::query()->where('lead_id', $lead->id)->where('direction', MessageDirection::Inbound)->latest('id')->value('channel');

        $last = $last instanceof \BackedEnum ? $last->value : $last;

        return in_array($last, $allowed, true) ? $last : $allowed[0];
    }

    /** What the message is for, in the order to try: a first word to a new customer, otherwise a follow-up. */
    private function purposes(Lead $lead): array
    {
        return $lead->first_contact_at === null
            ? ['welcome', 'interested']
            : ['interested_follow_up', 'nurture', 'reminder', 'reactivation'];
    }

    /** @return array<string,mixed> */
    private function none(string $reason, ?string $channel = null): array
    {
        return ['status' => 'none', 'reason' => $reason, 'channel' => $channel, 'template' => null, 'preview' => null, 'dropped' => [], 'id' => null, 'waiting_for_approval' => false];
    }
}
