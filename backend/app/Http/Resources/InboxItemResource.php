<?php

namespace App\Http\Resources;

use App\Domain\Automation\Thresholds;
use App\Domain\Leads\NextBestAction;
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
            // How long the customer has waited and how long the team may take: only while somebody owes them an answer.
            'sla' => $inbound && $this->lead ? $this->sla() : null,
            // What to do with this person next, and why: the same answer the lead page and the work queue give.
            'next_action' => $this->lead ? $this->nextAction($request) : null,
            'qualification' => $this->lead?->qualification_status?->value,
            'status' => $this->status?->value,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * The first-answer clock of a conversation the customer spoke last in: started by that message, with the
     * workspace's (or the project's) own target. `ok` while more than a quarter is left, `due_soon` after, `breached`
     * past the deadline. Never a made-up value: a conversation nobody owes an answer has none.
     *
     * @return array{state:string, target_minutes:int, deadline:string, minutes_left:int}|null
     */
    private function sla(): ?array
    {
        if ($this->created_at === null) {
            return null;
        }

        $target = Thresholds::forLead($this->lead, 'sla_minutes');
        $deadline = $this->created_at->copy()->addMinutes($target);
        $left = (int) now()->diffInMinutes($deadline, false);

        return [
            'state' => match (true) {
                $left < 0 => 'breached',
                $left <= max(1, (int) floor($target / 4)) => 'due_soon',
                default => 'ok',
            },
            'target_minutes' => $target,
            'deadline' => $deadline->toIso8601String(),
            'minutes_left' => $left,
        ];
    }

    /** @return array{action:string,urgency:string,reason:string} */
    private function nextAction(Request $request): array
    {
        // One workspace, one target: read once per request rather than per row.
        $target = $request->attributes->get('first_contact_target')
            ?? tap((int) ($request->user()?->tenant?->settings?->first_contact_target_minutes ?? 30),
                fn ($minutes) => $request->attributes->set('first_contact_target', $minutes));

        $result = app(NextBestAction::class)->for($this->lead, $target);

        return ['action' => $result['action'], 'urgency' => $result['urgency'], 'reason' => $result['reason']];
    }
}
