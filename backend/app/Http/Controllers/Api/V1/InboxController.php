<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Communications\CentreBoard;
use App\Domain\Communications\ChannelStatus;
use App\Domain\Inbox\InboxThreads;
use App\Domain\Leads\LeadIntelligence;
use App\Http\Controllers\Controller;
use App\Http\Resources\InboxItemResource;
use App\Models\InboxConversation;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadAssignmentService;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Every conversation in one place, newest first, one row per person.
 *
 * Built on the messages that already exist on each lead. A rep sees the conversations of the leads they may see
 * and no others: the same `visibleTo` the lead list uses.
 */
class InboxController extends Controller
{
    public function __construct(private readonly InboxThreads $threads, private readonly LeadAssignmentService $assignment) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $query = $this->base($request);

        if ($request->boolean('awaiting')) {
            $query->where('direction', 'inbound');
        }

        if ($request->boolean('late')) {
            $this->wasLate($query);
        }

        if ($request->boolean('soon')) {
            $this->wasSoon($query);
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
            ->with(['lead.inboxConversation', 'lead.assignee:id,uuid,name', 'lead.project:id,uuid,name,scoring,automation_settings']);

        $page = $query->paginate(max(1, min((int) $request->input('per_page', 25), 100)));

        // The next step comes from the same engine the Leads list uses, read for the whole page in a handful of grouped
        // queries (never one per conversation).
        app(LeadIntelligence::class)->attach(collect($page->items())->map(fn ($message) => $message->lead)->filter()->unique('id')->values());

        return ApiResponse::paginated($page, InboxItemResource::class);
    }

    /**
     * The numbers on the filter chips.
     *
     * The flat keys are the long-standing ones (what is unread, what waits for us, what is put aside or closed).
     * `show`, `where`, `channel` and `who` are one count for every chip of that row, each taken with the other rows
     * held at what the request has chosen — so a chip's number is the length of the list it opens.
     */
    public function counts(Request $request)
    {
        $user = $request->user();
        $count = fn (string $state, bool $awaiting = false, bool $unread = false) => $this->threads->whereState($this->base($request), $state)
            ->when($awaiting, fn ($q) => $q->where('direction', 'inbound'))
            ->when($unread, fn ($q) => $q->whereRaw(InboxThreads::UNREAD_SQL, [$user->id, $user->id]))
            ->count();

        $now = $this->selection($request);
        $tally = fn (array $over) => $this->tally($request, $over + $now);

        return ApiResponse::success([
            'unread' => $count('open', unread: true),
            'awaiting' => $count('open', awaiting: true),
            'snoozed' => $count('snoozed'),
            'closed' => $count('closed'),
            'show' => ['all' => $tally(['show' => 'all']), 'awaiting' => $tally(['show' => 'awaiting']), 'soon' => $tally(['show' => 'soon']), 'late' => $tally(['show' => 'late']), 'unread' => $tally(['show' => 'unread'])],
            'where' => ['open' => $tally(['where' => 'open']), 'snoozed' => $tally(['where' => 'snoozed']), 'closed' => $tally(['where' => 'closed'])],
            'channel' => ['all' => $tally(['channel' => 'all']), 'whatsapp' => $tally(['channel' => 'whatsapp']), 'email' => $tally(['channel' => 'email'])],
            'who' => ['all' => $tally(['who' => 'all']), 'mine' => $tally(['who' => 'mine']), 'unassigned' => $tally(['who' => 'unassigned'])],
            'owners' => $this->owners($request),
            // What waits for a person's yes before it reaches a customer (managers only; 0 for a rep, who has nothing to decide).
            'approvals' => $user->seesAllLeads() ? app(ChannelStatus::class)->waitingApprovals() : 0,
        ]);
    }

    /**
     * Who owns the conversations this user may see, with how many each owns (project and period held as chosen, the
     * owner filter itself left out so every name stays pickable). Managers only; a rep already sees just their own.
     *
     * @return list<array{id: string, name: string, n: int}>
     */
    private function owners(Request $request): array
    {
        if (! $request->user()->seesAllLeads()) {
            return [];
        }

        $leadIds = $this->base($request, null, null, false)->select('lead_messages.lead_id');

        return Lead::query()
            ->whereIn('id', $leadIds)
            ->whereNotNull('assigned_to')
            ->with('assignee:id,uuid,name')
            ->get(['id', 'assigned_to'])
            ->groupBy('assigned_to')
            ->map(fn ($rows) => ['id' => $rows->first()->assignee?->uuid, 'name' => (string) $rows->first()->assignee?->name, 'n' => $rows->count()])
            ->filter(fn ($o) => $o['id'] !== null)
            ->sortByDesc('n')
            ->values()
            ->all();
    }

    /** A customer's message that has waited past the same limit the centre's late card uses: the service level, breached. */
    private function wasLate($query): void
    {
        $query->where('direction', 'inbound')->where('lead_messages.created_at', '<=', now()->subMinutes(CentreBoard::LATE_MINUTES));
    }

    /** A customer's message that has waited half the limit but is not late yet: the service level, about to be breached. */
    private function wasSoon($query): void
    {
        $query->where('direction', 'inbound')
            ->where('lead_messages.created_at', '<=', now()->subMinutes(intdiv(CentreBoard::LATE_MINUTES, 2)))
            ->where('lead_messages.created_at', '>', now()->subMinutes(CentreBoard::LATE_MINUTES));
    }

    /** What the request has chosen on each row of chips, the same reading the list itself makes. */
    private function selection(Request $request): array
    {
        return [
            'show' => $request->boolean('late') ? 'late' : ($request->boolean('soon') ? 'soon' : ($request->boolean('awaiting') ? 'awaiting' : ($request->boolean('unread') ? 'unread' : 'all'))),
            'where' => in_array($state = $request->input('state'), ['closed', 'snoozed'], true) ? $state : 'open',
            'channel' => in_array($channel = $request->input('channel'), ['whatsapp', 'email'], true) ? $channel : 'all',
            'who' => $request->boolean('mine') ? 'mine' : ($request->boolean('unassigned') ? 'unassigned' : 'all'),
        ];
    }

    /** How many conversations one combination of the four rows lists. */
    private function tally(Request $request, array $on): int
    {
        $user = $request->user();

        $query = $this->base($request, $on['who'] === 'mine', $on['who'] === 'unassigned');
        $this->threads->whereState($query, $on['where']);

        return $query
            ->when($on['show'] === 'awaiting', fn ($q) => $q->where('direction', 'inbound'))
            ->when($on['show'] === 'late', fn ($q) => $this->wasLate($q))
            ->when($on['show'] === 'soon', fn ($q) => $this->wasSoon($q))
            ->when($on['show'] === 'unread', fn ($q) => $q->whereRaw(InboxThreads::UNREAD_SQL, [$user->id, $user->id]))
            ->when($on['channel'] !== 'all', fn ($q) => $q->where('channel', $on['channel']))
            ->count();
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

    /**
     * The same actions as one conversation, over many at once: read, unread, snooze, close, reopen and assign.
     *
     * Each lead goes through exactly the rule the single action uses — the ones this person may see, and for
     * assigning, the ones this person may hand on — so a bulk request is never a way round a single one. What was
     * not done is reported by id with its reason; the rest still happens.
     */
    public function bulk(Request $request)
    {
        $user = $request->user();
        abort_if($user->isExternal(), 403, 'Your role does not include this.');

        $data = $request->validate([
            'action' => ['required', Rule::in(['read', 'unread', 'snooze', 'close', 'reopen', 'assign'])],
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['uuid', 'distinct'],
            'until' => ['required_if:action,snooze', 'nullable', 'date', 'after:now', 'before:+90 days'],
            'assigned_to' => ['nullable', 'uuid'],
        ]);

        $assignee = null;

        if ($data['action'] === 'assign' && filled($data['assigned_to'] ?? null)) {
            $assignee = User::query()->where('tenant_id', $user->tenant_id)->where('uuid', $data['assigned_to'])->where('is_active', true)->first();
            abort_unless($assignee, 422, 'This user is not available.');
        }

        $leads = Lead::query()->visibleTo($user)->whereIn('uuid', $data['ids'])->get()->keyBy('uuid');
        $done = 0;
        $skipped = [];

        foreach ($data['ids'] as $id) {
            $lead = $leads->get($id);

            if (! $lead) {
                $skipped[] = ['id' => $id, 'reason' => 'not_found'];

                continue;
            }

            if ($data['action'] === 'assign' && ! Gate::forUser($user)->allows('assign', $lead)) {
                $skipped[] = ['id' => $id, 'reason' => 'forbidden'];

                continue;
            }

            match ($data['action']) {
                'read' => $this->threads->markRead($lead, $user),
                'unread' => $this->threads->markUnread($lead, $user),
                'snooze' => $this->threads->snooze($lead, $user, Carbon::parse($data['until'])),
                'close' => $this->threads->close($lead, $user),
                'reopen' => $this->threads->reopen($lead, $user),
                'assign' => $this->assignment->assign($lead, $assignee, $user),
            };

            $done++;
        }

        return ApiResponse::success(['done' => $done, 'skipped' => $skipped]);
    }

    /** One row per person: the latest message of each lead this user may see, before any state filter. */
    private function base(Request $request, ?bool $mine = null, ?bool $unassigned = null, bool $withOwner = true)
    {
        // Same rule as a lead's own conversation: a window for outsiders is not the conversations.
        abort_if($request->user()->isExternal(), 403, 'Your role does not include this.');

        $query = $this->threads->latestFor(
            $request->user(),
            $mine ?? $request->boolean('mine'),
            $unassigned ?? $request->boolean('unassigned'),
            trim((string) $request->input('search', '')),
        );

        // A project and a period narrow the whole screen, counts included: every chip reads the same base.
        if (is_string($project = $request->input('project')) && preg_match('/^[0-9a-f-]{36}$/i', $project)) {
            $query->whereHas('lead.project', fn ($p) => $p->where('uuid', $project));
        }

        // One colleague's conversations; an unknown or foreign id lists nothing, never everyone's.
        if ($withOwner && is_string($owner = $request->input('owner')) && preg_match('/^[0-9a-f-]{36}$/i', $owner)) {
            $query->whereHas('lead.assignee', fn ($a) => $a->where('uuid', $owner));
        }

        if (in_array($days = (int) $request->input('period'), [7, 30, 90], true)) {
            $query->where('lead_messages.created_at', '>=', now()->subDays($days));
        }

        return $query;
    }
}
