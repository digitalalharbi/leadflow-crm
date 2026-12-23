<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inbox\InboxThreads;
use App\Http\Controllers\Controller;
use App\Http\Resources\InboxItemResource;
use App\Models\InboxConversation;
use App\Models\Lead;
use App\Models\LeadMessage;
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

        return ApiResponse::paginated(
            $query->paginate(max(1, min((int) $request->input('per_page', 25), 100))),
            InboxItemResource::class,
        );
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
            'show' => ['all' => $tally(['show' => 'all']), 'awaiting' => $tally(['show' => 'awaiting']), 'unread' => $tally(['show' => 'unread'])],
            'where' => ['open' => $tally(['where' => 'open']), 'snoozed' => $tally(['where' => 'snoozed']), 'closed' => $tally(['where' => 'closed'])],
            'channel' => ['all' => $tally(['channel' => 'all']), 'whatsapp' => $tally(['channel' => 'whatsapp']), 'email' => $tally(['channel' => 'email'])],
            'who' => ['all' => $tally(['who' => 'all']), 'mine' => $tally(['who' => 'mine']), 'unassigned' => $tally(['who' => 'unassigned'])],
        ]);
    }

    /** What the request has chosen on each row of chips, the same reading the list itself makes. */
    private function selection(Request $request): array
    {
        return [
            'show' => $request->boolean('awaiting') ? 'awaiting' : ($request->boolean('unread') ? 'unread' : 'all'),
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
    private function base(Request $request, ?bool $mine = null, ?bool $unassigned = null)
    {
        $mine ??= $request->boolean('mine');
        $unassigned ??= $request->boolean('unassigned');
        $user = $request->user();

        // Same rule as a lead's own conversation: a window for outsiders is not the conversations.
        abort_if($user->isExternal(), 403, 'Your role does not include this.');

        $latest = LeadMessage::query()->selectRaw('max(id)')->groupBy('lead_id');

        $query = LeadMessage::query()
            ->whereIn('lead_messages.id', $latest)
            ->whereHas('lead', function ($lead) use ($user, $request, $mine, $unassigned) {
                $lead->visibleTo($user);

                // Whose conversations: mine, or the ones nobody owns yet. Both narrow what visibleTo already allows.
                if ($mine) {
                    $lead->where('assigned_to', $user->id);
                } elseif ($unassigned) {
                    $lead->whereNull('assigned_to');
                }

                if (filled($search = trim((string) $request->input('search', '')))) {
                    $lead->where('full_name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
                }
            })
            ->with('lead:id,uuid,tenant_id,project_id,full_name,assigned_to,status,qualification_status', 'lead.assignee:id,uuid,name', 'lead.project:id,automation_settings,scoring')
            ->latest('lead_messages.id');

        return $query;
    }
}
