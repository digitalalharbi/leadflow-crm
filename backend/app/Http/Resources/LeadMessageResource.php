<?php

namespace App\Http\Resources;

use App\Domain\Messaging\FailureReasons;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'direction' => $this->direction?->value,
            'channel' => $this->channel?->value,
            'message_type' => $this->message_type,
            'template_name' => $this->template_name,
            'subject' => $this->subject,
            'body' => $this->body,
            'status' => $this->status?->value,
            // Written by the system — a rule or an auto-reply — and not by a person of ours.
            'automated' => $this->direction?->value === 'outbound' && $this->user_id === null,

            'scheduled_for' => $this->scheduled_for?->toIso8601String(),
            // Held back by the workspace's quiet hours: why, and the time it now waits for. Null for everything else.
            'deferred' => $this->status?->value === 'pending' && ($this->context['deferred']['code'] ?? null) !== null
                ? ['code' => $this->context['deferred']['code'], 'until' => $this->scheduled_for?->toIso8601String(), 'from' => $this->context['deferred']['from'] ?? null]
                : null,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),

            // The code is for support; the reason is what a rep can act on.
            'failure_code' => $this->failure_code,
            'failure_reason' => $this->failure_reason,
            // Whose move it is, in the same groups the delivery board uses, and whether a person may press "again".
            'failure' => $this->status?->value === 'failed' && $this->direction?->value === 'outbound'
                ? FailureReasons::classify($this->failure_code, $this->failure_reason)
                : null,
            'can_retry' => $this->status?->value === 'failed' && $this->direction?->value === 'outbound'
                && (int) ($this->context['manual_retries'] ?? 0) < 3
                && FailureReasons::classify($this->failure_code, $this->failure_reason)['kind'] !== FailureReasons::CONSENT,

            // Email only: where the delivery story of this message stands, in the channel's own words. A bounce is a
            // failure with a reason, never a "sent".
            'delivery' => $this->channel?->value === 'email' ? $this->emailDelivery() : null,
            // The connected mailbox it left from or arrived in, when it went through one.
            'via' => $this->channel?->value === 'email' ? ($this->context['via'] ?? null) : null,

            'sent_by' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->uuid,
                'name' => $this->user->name,
            ] : null),

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** @return 'received'|'bounced'|'failed'|'queued'|'sent'|'delivered'|'opened' */
    private function emailDelivery(): string
    {
        $status = $this->status?->value;

        return match (true) {
            $status === 'received' => 'received',
            $this->failure_code === 'bounced' => 'bounced',
            $status === 'failed' => 'failed',
            $status === 'pending' => 'queued',
            $this->read_at !== null || $status === 'read' => 'opened',
            $status === 'delivered' => 'delivered',
            default => 'sent',
        };
    }
}
