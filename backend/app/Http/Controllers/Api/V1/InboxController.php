<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inbox\InboxThreads;
use App\Http\Controllers\Controller;
use App\Http\Resources\InboxItemResource;
use App\Models\InboxConversation;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Every conversation in one place, newest first, one row per person.
 *
 * Built on the messages that already exist on each lead. A rep sees the conversations of the leads they may see
 * and no others: the same `visibleTo` the lead list uses.
 */
class InboxController extends Controller
{
    public function __construct(private readonly InboxThreads $threads) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $query = $this->base($request);

        if ($request->boolean('awaiting')) {
            $query->where('direction', 'inbound');
        }

        if ($request->boolean('unread')) {
            $query->whereRaw(InboxThreads::UNREAD_SQL, [$user->id, $user->id]);
        }

        // Open by default: what was closed or put aside waits until it is asked for, or until the customer writes.
        $this->threads->whereState($query, in_array($state = $request->input('state'), ['closed', 'snoozed', 'all'], true) ? $state : 'open');

        if (in_array($channel = $request->input('channel'), ['whatsapp', 'email'], true)) {
            $query->where('channel', $channel);
        }

        $query->select('lead_messages.*')
            ->selectRaw(InboxThreads::UNREAD_SQL.' as is_unread', [$user->id, $user->id])
            ->with('lead.inboxConversation');

        return ApiResponse::paginated(
            $query->paginate(max(1, min((int) $request->input('per_page', 25), 100))),
            InboxItemResource::class,
        );
    }

    /** The numbers on the filter chips: what is unread, what waits for us, what is put aside or closed. */
    public function counts(Request $request)
    {
        $user = $request->user();
        $count = fn (string $state, bool $awaiting = false, bool $unread = false) => $this->threads->whereState($this->base($request), $state)
            ->when($awaiting, fn ($q) => $q->where('direction', 'inbound'))
            ->when($unread, fn ($q) => $q->whereRaw(InboxThreads::UNREAD_SQL, [$user->id, $user->id]))
            ->count();

        return ApiResponse::success([
            'unread' => $count('open', unread: true),
            'awaiting' => $count('open', awaiting: true),
            'snoozed' => $count('snoozed'),
            'closed' => $count('closed'),
        ]);
    }

    /** Read, unread, snooze, close, reopen. Reading is personal; the rest are the team's. */
    public function state(Request $request, string $uuid)
    {
        $user = $request->user();
        abort_if($user->isExternal(), 403, 'Your role does not include this.');

        $data = $request->validate([
            'action' => ['required', Rule::in(['read', 'unread', 'snooze', 'close', 'reopen'])],
            'until' => ['required_if:action,snooze', 'nullable', 'date', 'after:now', 'before:+90 days'],
        ]);

        $lead = Lead::query()->visibleTo($user)->where('uuid', $uuid)->firstOrFail();

        match ($data['action']) {
            'read' => $this->threads->markRead($lead, $user),
            'unread' => $this->threads->markUnread($lead, $user),
            'snooze' => $this->threads->snooze($lead, $user, Carbon::parse($data['until'])),
            'close' => $this->threads->close($lead, $user),
            'reopen' => $this->threads->reopen($lead, $user),
        };

        $row = InboxConversation::query()->where('lead_id', $lead->id)->first();

        return ApiResponse::success(['state' => [
            'snoozed_until' => $row?->snoozed_until?->toIso8601String(),
            'closed' => $row?->closed_at !== null,
        ]]);
    }

    /** One row per person: the latest message of each lead this user may see, before any state filter. */
    private function base(Request $request)
    {
        $user = $request->user();

        // Same rule as a lead's own conversation: a window for outsiders is not the conversations.
        abort_if($user->isExternal(), 403, 'Your role does not include this.');

        $latest = LeadMessage::query()->selectRaw('max(id)')->groupBy('lead_id');

        $query = LeadMessage::query()
            ->whereIn('lead_messages.id', $latest)
            ->whereHas('lead', function ($lead) use ($user, $request) {
                $lead->visibleTo($user);

                // Whose conversations: mine, or the ones nobody owns yet. Both narrow what visibleTo already allows.
                if ($request->boolean('mine')) {
                    $lead->where('assigned_to', $user->id);
                } elseif ($request->boolean('unassigned')) {
                    $lead->whereNull('assigned_to');
                }

                if (filled($search = trim((string) $request->input('search', '')))) {
                    $lead->where('full_name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                }
            })
            ->with('lead:id,uuid,full_name,assigned_to,status', 'lead.assignee:id,uuid,name')
            ->latest('lead_messages.id');

        return $query;
    }
}
