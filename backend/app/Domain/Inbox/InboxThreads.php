<?php

namespace App\Domain\Inbox;

use App\Models\InboxConversation;
use App\Models\InboxRead;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the team and each person have done with a conversation: read it, put it aside, closed it.
 *
 * A closed or snoozed conversation comes back by itself when the customer writes again — nothing a rep set aside can
 * hide a customer who is waiting. Every row is tenant-scoped; the lead is resolved under the same scope.
 */
class InboxThreads
{
    /** The conversation of one lead is read, for this person, up to its latest message. */
    public function markRead(Lead $lead, User $user): void
    {
        $latest = (int) LeadMessage::query()->where('lead_id', $lead->id)->max('id');

        InboxRead::updateOrCreate(
            ['lead_id' => $lead->id, 'user_id' => $user->id],
            ['read_up_to_id' => $latest, 'marked_unread' => false],
        );
    }

    public function markUnread(Lead $lead, User $user): void
    {
        InboxRead::updateOrCreate(['lead_id' => $lead->id, 'user_id' => $user->id], ['marked_unread' => true]);
    }

    public function snooze(Lead $lead, User $by, CarbonInterface $until): void
    {
        InboxConversation::updateOrCreate(
            ['lead_id' => $lead->id],
            ['snoozed_until' => $until, 'snoozed_at' => now(), 'closed_at' => null, 'updated_by' => $by->id],
        );
    }

    public function close(Lead $lead, User $by): void
    {
        InboxConversation::updateOrCreate(
            ['lead_id' => $lead->id],
            ['closed_at' => now(), 'snoozed_until' => null, 'snoozed_at' => null, 'updated_by' => $by->id],
        );
    }

    /** Back in the open list: no longer closed and no longer put aside. */
    public function reopen(Lead $lead, User $by): void
    {
        InboxConversation::updateOrCreate(
            ['lead_id' => $lead->id],
            ['closed_at' => null, 'snoozed_until' => null, 'snoozed_at' => null, 'updated_by' => $by->id],
        );
    }

    /**
     * One row per person: the latest message of each lead this user may see, before any state filter.
     *
     * The single definition of "a conversation" — the inbox list, its chip counts and the communications centre all
     * read it, so a number on a card is the length of the list it opens.
     */
    public function latestFor(User $user, bool $mine = false, bool $unassigned = false, string $search = ''): Builder
    {
        $latest = LeadMessage::query()->selectRaw('max(id)')->groupBy('lead_id');

        return LeadMessage::query()
            ->whereIn('lead_messages.id', $latest)
            ->whereHas('lead', function ($lead) use ($user, $mine, $unassigned, $search) {
                $lead->visibleTo($user);

                // Whose conversations: mine, or the ones nobody owns yet. Both narrow what visibleTo already allows.
                if ($mine) {
                    $lead->where('assigned_to', $user->id);
                } elseif ($unassigned) {
                    $lead->whereNull('assigned_to');
                }

                if ($search !== '') {
                    $lead->where('full_name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                }
            })
            ->with('lead:id,uuid,tenant_id,project_id,full_name,assigned_to,status,qualification_status', 'lead.assignee:id,uuid,name', 'lead.project:id,automation_settings,scoring')
            ->latest('lead_messages.id');
    }

    /** Narrow a query over the latest message of each lead to one state: open, snoozed or closed. */
    public function whereState(Builder $messages, string $state): Builder
    {
        $hasState = fn (string $column) => fn ($c) => $c
            ->whereColumn('inbox_conversations.lead_id', 'lead_messages.lead_id')
            ->whereNotNull($column)
            // The customer wrote after it was set aside: it is open again.
            ->whereNotExists(fn ($m) => $m->selectRaw('1')->from('lead_messages as later')
                ->whereColumn('later.lead_id', 'inbox_conversations.lead_id')
                ->whereColumn('later.tenant_id', 'inbox_conversations.tenant_id')
                ->where('later.direction', 'inbound')
                ->whereColumn('later.created_at', '>', 'inbox_conversations.'.($column === 'closed_at' ? 'closed_at' : 'snoozed_at')));

        $closed = fn ($q) => $q->whereExists(fn ($c) => $this->tenantRows($c)->where(fn ($w) => $hasState('closed_at')($w)));
        $snoozed = fn ($q) => $q->whereExists(fn ($c) => $this->tenantRows($c)->where(fn ($w) => $hasState('snoozed_until')($w))->where('inbox_conversations.snoozed_until', '>', now()));

        return match ($state) {
            'closed' => $messages->where($closed),
            'snoozed' => $messages->where($snoozed),
            'all' => $messages,
            default => $messages->whereNot($closed)->whereNot($snoozed),
        };
    }

    private function tenantRows($query)
    {
        return $query->selectRaw('1')->from('inbox_conversations')
            ->whereColumn('inbox_conversations.tenant_id', 'lead_messages.tenant_id');
    }

    /** SQL for "this person has not read the latest message" — a binding for the user id follows. */
    public const UNREAD_SQL = "((lead_messages.direction = 'inbound' and lead_messages.id > coalesce((select r.read_up_to_id from inbox_reads r where r.lead_id = lead_messages.lead_id and r.tenant_id = lead_messages.tenant_id and r.user_id = ?), 0))
        or exists (select 1 from inbox_reads r2 where r2.lead_id = lead_messages.lead_id and r2.tenant_id = lead_messages.tenant_id and r2.user_id = ? and r2.marked_unread))";
}
