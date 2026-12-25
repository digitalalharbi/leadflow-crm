<?php

namespace App\Domain\Communications;

use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Email\EmailManager;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappSender;

/**
 * Where each customer channel stands for this workspace, in one answer.
 *
 * Honest by construction: a channel without credentials is `awaiting_credentials`, the sandbox says it is a sandbox,
 * and a configured one is `configured`, never "verified" — the proof of a real round trip lives in the readiness
 * ladder, not here. The rules block restates what the senders enforce on the server; it is read, never applied here.
 */
class ChannelStatus
{
    public function __construct(private WhatsappManager $whatsapp, private EmailManager $email) {}

    /** @return array<string,mixed> */
    public function report(User $user): array
    {
        $integration = $this->whatsapp->integration();
        $wa = $this->whatsapp->describe($integration);

        $mailMode = $this->email->provider();
        $mailState = match (true) {
            $mailMode !== 'mock' => 'configured',
            app()->environment('local', 'testing') => 'sandbox',
            default => 'awaiting_credentials',
        };

        $settings = TenantSetting::query()->first();

        $templates = MessageTemplate::query()->where('channel', 'whatsapp')->where('is_active', true);

        return [
            'whatsapp' => $wa + [
                'catalogue' => $this->whatsapp->registry()->catalogue(),
                'templates' => [
                    'active' => (clone $templates)->count(),
                    'approved' => (clone $templates)->get()->filter(fn (MessageTemplate $t) => $t->canStartConversation())->count(),
                ],
            ],
            'email' => [
                'provider' => $mailMode,
                'state' => $mailState,
                'can_send' => $mailState !== 'awaiting_credentials',
                'replies_tracked' => $this->email->mailbox() !== null || (filled(config('services.email_inbound.domain')) && filled(config('services.email_inbound.secret'))),
            ],
            'rules' => [
                'whatsapp_window_hours' => WhatsappSender::WINDOW_HOURS,
                'template_only_outside_window' => $this->whatsapp->registry()->can($wa['provider'], 'template_only_outside_window'),
                'opt_out_respected' => true,
                'per_lead_per_minute' => (int) config('integrations.whatsapp.messages_per_lead_per_minute'),
                'quiet_hours' => [
                    'enabled' => (bool) ($settings?->quiet_hours_enabled ?? false),
                    'start' => $settings?->quiet_hours_start,
                    'end' => $settings?->quiet_hours_end,
                ],
            ],
            // What waits for a person's yes before it can reach a customer: an assistant's or a rule's proposed message.
            'approvals' => ['waiting' => $user->seesAllLeads() ? $this->waiting() : 0],
        ];
    }

    public function waitingApprovals(): int
    {
        return $this->waiting();
    }

    private function waiting(): int
    {
        return AutomationActionLog::query()
            ->where('result', AutomationActionLog::NEEDS_HUMAN)->where('mode', AutomationRule::MODE_RECOMMEND)
            ->whereNotNull('action')->whereNull('decided_at')
            ->whereIn('lead_id', Lead::query()->select('leads.id'))
            ->where('created_at', '>=', now()->subDays(7))
            ->count();
    }
}
