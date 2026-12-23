<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One conversation in the inbox: the person and the last thing said, not the whole thread. */
class InboxItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $inbound = $this->direction?->value === 'inbound';

        return [
            'lead' => [
                'id' => $this->lead?->uuid,
                'full_name' => $this->lead?->full_name,
            ],
            // Who owns the person: a conversation nobody owns is the one to pick up.
            'owner' => $this->lead?->assignee?->name,
            'owner_id' => $this->lead?->assignee?->uuid,
            // Where the person is in the pipeline: the next step is read off the conversation.
            'stage' => $this->lead?->status?->value,
            // Not read by the person asking; and what the team did with it: put aside until, or closed.
            'unread' => (bool) ($this->is_unread ?? false),
            'snoozed_until' => $this->lead?->inboxConversation?->snoozed_until?->isFuture() ? $this->lead->inboxConversation->snoozed_until->toIso8601String() : null,
            'closed' => $this->lead?->inboxConversation?->closed_at !== null,
            'channel' => $this->channel?->value,
            'direction' => $this->direction?->value,
            'automated' => $this->direction?->value === 'outbound' && $this->user_id === null,
            // The customer spoke last: somebody owes them an answer.
            'awaiting_reply' => $inbound,
            'preview' => $this->body !== null ? mb_substr(trim($this->body), 0, 140) : null,
            'status' => $this->status?->value,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
