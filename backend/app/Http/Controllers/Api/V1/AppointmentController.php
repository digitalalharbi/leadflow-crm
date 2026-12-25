<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\RealEstate\VisitConflict;
use App\Domain\Visits\VisitWorkflow;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Property;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Meetings.
 *
 * Booking one moves the lead to the appointment stage by itself. Asking a rep
 * to record the meeting and then separately drag the card is exactly the manual
 * step this product exists to remove — and it is the step people forget, which
 * is how a pipeline ends up disagreeing with the calendar.
 */
class AppointmentController extends Controller
{
    public function __construct(private VisitWorkflow $visits) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'assignee' => ['nullable', 'uuid'], 'project_id' => ['nullable', 'uuid']]);

        $appointments = Appointment::query()
            ->with(['lead:id,uuid,full_name,phone,status', 'assignee:id,uuid,name', 'project:id,uuid,name', 'property:id,uuid,title'])
            ->when($request->filled('lead_id'), fn ($q) => $q->whereHas('lead',
                fn ($l) => $l->where('uuid', $request->input('lead_id'))))
            // One project's visits. Resolved through the tenant-scoped Project, so another workspace's id matches nothing.
            ->when($request->filled('project_id'), fn ($q) => $q->whereHas('project', fn ($p) => $p->where('uuid', $request->input('project_id'))))
            ->when($request->input('bucket') === 'upcoming', fn ($q) => $q->upcoming())
            ->when($request->input('bucket') === 'awaiting_outcome', fn ($q) => $q->awaitingOutcome())
            ->when($request->input('bucket') === 'requested', fn ($q) => $q->requested())
            // Done, and nobody has said what came of it.
            ->when($request->input('bucket') === 'needs_result', fn ($q) => $q->where(fn ($w) => $w->where('status', Appointment::COMPLETED)->whereNull('outcome')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            // A calendar window: the visits with a time between two days, optionally one person's.
            ->when($request->filled('from'), fn ($q) => $q->where('scheduled_at', '>=', Carbon::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('scheduled_at', '<=', Carbon::parse($request->input('to'))->endOfDay()))
            ->when($request->filled('assignee'), fn ($q) => $q->whereHas('assignee', fn ($u) => $u->where('uuid', $request->input('assignee'))))
            // A rep sees their own meetings unless they are allowed all leads.
            ->when(! $request->user()->seesAllLeads(),
                fn ($q) => $q->where('assigned_to', $request->user()->id))
            // A request has no time yet: it goes first, oldest ask on top.
            ->orderByRaw('scheduled_at is null desc')
            ->orderBy('scheduled_at')
            ->orderBy('requested_at')
            ->paginate(min((int) $request->input('per_page', 25), 100));

        return ApiResponse::paginated($appointments, AppointmentResource::class);
    }

    /**
     * What the month and day views draw: one thin row per visit with a time inside a window of at most 62 days
     * (its moment, status and who holds it), under the same visibility as the list. Thin on purpose: a month of
     * chips needs no customer names, and the day view opens the full list for the one day.
     */
    public function calendar(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'assignee' => ['nullable', 'uuid']]);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        abort_if($from->diffInDays($to) > 62, 422, 'A calendar window covers at most two months.');

        $rows = Appointment::query()
            ->whereBetween('scheduled_at', [$from, $to])
            ->whereNotIn('status', [Appointment::CANCELLED])
            ->when($request->filled('assignee'), fn ($q) => $q->whereHas('assignee', fn ($u) => $u->where('uuid', $data['assignee'])))
            ->when(! $request->user()->seesAllLeads(), fn ($q) => $q->where('assigned_to', $request->user()->id))
            ->orderBy('scheduled_at')->limit(1500)
            ->get(['id', 'uuid', 'scheduled_at', 'status']);

        return ApiResponse::success(['visits' => $rows->map(fn (Appointment $a) => [
            'id' => $a->uuid, 'at' => $a->scheduled_at?->toIso8601String(), 'status' => $a->status === 'scheduled' ? 'confirmed' : $a->status,
        ])->all(), 'truncated' => $rows->count() >= 1500]);
    }

    /**
     * How many live visits each person holds in a window, counted by the server over every visit the viewer may see.
     * The week view reads a page of at most 100 rows, so a number added up from that page undercounts a busy week; this
     * is the number the chips show. Cancelled visits do not count, a rep sees only their own, and unassigned requests
     * are counted apart (they hold nobody's diary yet).
     */
    public function load(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        abort_if($from->diffInDays($to) > 62, 422, 'A calendar window covers at most two months.');

        $base = fn () => Appointment::query()
            ->whereBetween('scheduled_at', [$from, $to])
            ->whereNotIn('status', [Appointment::CANCELLED])
            ->when(! $request->user()->seesAllLeads(), fn ($q) => $q->where('assigned_to', $request->user()->id));

        $per = $base()->whereNotNull('assigned_to')->selectRaw('assigned_to, count(*) as visits')->groupBy('assigned_to')->pluck('visits', 'assigned_to');
        $names = User::query()->whereIn('id', $per->keys())->get(['id', 'uuid', 'name'])->keyBy('id');

        return ApiResponse::success([
            'people' => $per->map(fn ($visits, $id) => ['id' => $names[$id]->uuid ?? null, 'name' => $names[$id]->name ?? null, 'visits' => (int) $visits])
                ->filter(fn (array $row) => $row['id'] !== null)->sortByDesc('visits')->values()->all(),
            'unassigned' => $base()->whereNull('assigned_to')->count(),
            'total' => $base()->count(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'lead_id' => ['required', 'string'],
            // Left out, the visit is a request: somebody wants to come, nobody has said when.
            'scheduled_at' => ['nullable', 'date', 'after:now'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:480'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'property_id' => ['nullable', 'string'],
            'override_conflicts' => ['nullable', 'boolean'],
        ]);

        $lead = Lead::where('uuid', $data['lead_id'])->firstOrFail();
        $this->authorize('update', $lead);

        $extra = array_filter([
            'duration_minutes' => $data['duration_minutes'] ?? 60,
            'location' => $data['location'] ?? null,
            'notes' => $data['notes'] ?? null,
            'property_id' => ! empty($data['property_id']) ? Property::where('uuid', $data['property_id'])->value('id') : null,
        ], fn ($value) => $value !== null);

        try {
            $appointment = empty($data['scheduled_at'])
                ? $this->visits->request($lead, $request->user(), 'rep', $extra)
                : $this->visits->book($lead, $request->user(), Carbon::parse($data['scheduled_at']), $extra + ['override_conflicts' => (bool) ($data['override_conflicts'] ?? false)]);
        } catch (VisitConflict $e) {
            return $this->conflict($e);
        }

        return ApiResponse::created([
            'appointment' => new AppointmentResource($appointment->fresh()->load('lead', 'assignee', 'project', 'property')),
        ]);
    }

    public function update(Request $request, string $uuid)
    {
        $appointment = Appointment::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $appointment->lead);

        $data = $request->validate([
            'status' => ['sometimes', Rule::in([...Appointment::STATUSES, 'scheduled'])],
            'scheduled_at' => ['sometimes', 'date'],
            'duration_minutes' => ['sometimes', 'integer', 'min:5', 'max:480'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'outcome_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'override_conflicts' => ['sometimes', 'boolean'],
            'assigned_to' => ['sometimes', 'uuid'],
        ]);

        // Handing a visit to somebody else is the floor manager's call; the person is looked up inside this workspace.
        if (isset($data['assigned_to'])) {
            abort_unless($request->user()->seesAllLeads(), 403);
            $assignee = User::query()->where('tenant_id', app(TenantContext::class)->id())->where('uuid', $data['assigned_to'])->where('is_active', true)->firstOrFail();

            try {
                $appointment = $this->visits->assign($appointment, $assignee, $request->user(), $data);
            } catch (VisitConflict $e) {
                return $this->conflict($e);
            }
        }

        unset($data['assigned_to']);

        $to = $data['status'] ?? null;
        $to = $to === 'scheduled' ? Appointment::CONFIRMED : $to;
        unset($data['status']);

        /*
         * A new time on a visit that is already booked is a reschedule, whatever the caller called
         * it: the count and the story must say the visit moved.
         */
        $moved = isset($data['scheduled_at']) && in_array($appointment->status, Appointment::BOOKED, true)
            && Carbon::parse($data['scheduled_at'])->ne($appointment->scheduled_at);

        if ($moved && ($to === null || $to === Appointment::CONFIRMED)) {
            $to = Appointment::RESCHEDULED;
        }

        $plain = array_diff_key($data, ['scheduled_at' => 1]);

        unset($plain['override_conflicts']);

        try {
            if ($to !== null && $to !== $appointment->status && ! ($to === Appointment::CONFIRMED && $appointment->status === 'scheduled')) {
                $appointment = $this->visits->transition($appointment, $to, $request->user(), $data);
                $plain = array_diff_key($plain, ['location' => 1, 'outcome_note' => 1]);
            } elseif (isset($data['scheduled_at'])) {
                $plain['scheduled_at'] = $data['scheduled_at'];
            }
        } catch (VisitConflict $e) {
            return $this->conflict($e);
        }

        $plain && $appointment->update($plain);

        return ApiResponse::success([
            'appointment' => new AppointmentResource($appointment->fresh()->load('lead', 'assignee', 'project', 'property')),
        ]);
    }

    /** The one move a screen button means: confirm, reschedule, cancel, mark done, mark missed. */
    public function transition(Request $request, string $uuid)
    {
        $appointment = Appointment::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $appointment->lead);

        $data = $request->validate([
            'to' => ['required', Rule::in(Appointment::STATUSES)],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:255'],
            'override_conflicts' => ['nullable', 'boolean'],
        ]);

        try {
            $appointment = $this->visits->transition($appointment, $data['to'], $request->user(), $data);
        } catch (VisitConflict $e) {
            return $this->conflict($e);
        }

        return ApiResponse::success(['appointment' => new AppointmentResource($appointment->load('lead', 'assignee', 'project', 'property'))]);
    }

    /** What came of the visit: interested, follow-up, reservation or lost. */
    public function outcome(Request $request, string $uuid)
    {
        $appointment = Appointment::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $appointment->lead);

        $data = $request->validate([
            'outcome' => ['required', Rule::in(Appointment::OUTCOMES)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $appointment = $this->visits->outcome($appointment, $data['outcome'], $request->user(), $data['note'] ?? null);

        return ApiResponse::success(['appointment' => new AppointmentResource($appointment->load('lead', 'assignee', 'project', 'property'))]);
    }

    /** The booking collides: 409 with what it collides with, so the screen can offer another time or an override. */
    private function conflict(VisitConflict $e)
    {
        return ApiResponse::error('visit_conflict', ['conflicts' => $e->conflicts], 409);
    }
}
