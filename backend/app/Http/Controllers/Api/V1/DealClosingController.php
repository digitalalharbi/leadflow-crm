<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\RealEstate\DealClosing;
use App\Http\Controllers\Controller;
use App\Models\DealEntry;
use App\Models\DealStep;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The offer, the booking and the closing of one customer's deal — and the confirmed money behind the owner report.
 * Every route finds its customer, step, project or unit by uuid under the workspace's scope, so another
 * workspace's id is a 404, and the customer must be one this person may work (`update` on the lead).
 */
class DealClosingController extends Controller
{
    public function __construct(private DealClosing $closing, private AuditLogger $audit) {}

    public function index(string $uuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        return ApiResponse::success(['steps' => self::steps($lead)]);
    }

    /** Make an offer, hold a unit (booking), or lose the deal with its reason. */
    public function store(Request $request, string $uuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);

        $data = $request->validate([
            'kind' => ['required', Rule::in(['offer', 'booking', 'lost'])],
            'property_id' => ['nullable', 'uuid'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'hold_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'note' => ['nullable', 'string', 'max:2000'],
            'lost_reason_id' => ['required_if:kind,lost', 'nullable', 'uuid'],
        ]);

        $property = ! empty($data['property_id']) ? Property::where('uuid', $data['property_id'])->firstOrFail() : null;

        if ($data['kind'] === 'lost') {
            $this->closing->lose($lead, $request->user(), $data['lost_reason_id'], $data['note'] ?? null);

            return ApiResponse::success(['steps' => self::steps($lead->refresh())]);
        }

        $step = $data['kind'] === 'offer'
            ? $this->closing->offer($lead, $request->user(), $property, $data)
            : $this->closing->book($lead, $request->user(), $property, $data);

        return ApiResponse::created(['step' => self::present($step), 'steps' => self::steps($lead->refresh())]);
    }

    /** accept · reject · withdraw an offer; confirm · extend · cancel a booking; close the sale. */
    public function decide(Request $request, string $uuid, string $stepUuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);
        $step = DealStep::where('uuid', $stepUuid)->where('lead_id', $lead->id)->firstOrFail();

        $data = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'reject', 'withdraw', 'confirm', 'extend', 'cancel', 'close'])],
            'reason' => ['nullable', 'string', 'max:255'],
            'days' => ['nullable', 'integer', 'min:1', 'max:14'],
            'deal_value' => ['required_if:decision,close', 'nullable', 'numeric', 'gt:0'],
        ]);

        $actor = $request->user();

        // The hold is a promise on a unit: confirming, extending, releasing or closing it takes the reservations permission
        // in addition to working the customer, the same one the reservations screen asks for.
        if (in_array($data['decision'], ['confirm', 'extend', 'cancel', 'close'], true)) {
            abort_unless(Permissions::has($actor, 'reservations.edit', $lead->project_id), 403);
        }

        match ($data['decision']) {
            'accept', 'reject', 'withdraw' => $this->closing->decideOffer($step, $actor, $data['decision'], $data['reason'] ?? null),
            'confirm' => $this->closing->confirmBooking($step, $actor),
            'extend' => $this->closing->extend($step, $actor, (int) ($data['days'] ?? 3)),
            'cancel' => $this->closing->cancelBooking($step, $actor, $data['reason'] ?? null),
            'close' => $this->closing->close($step, $actor, (float) $data['deal_value']),
        };

        return ApiResponse::success(['steps' => self::steps($lead->refresh())]);
    }

    /** A person confirms the revenue of a won customer. Needs the revenue permission. */
    public function revenue(Request $request, string $uuid)
    {
        abort_unless(Permissions::has($request->user(), 'revenue.view'), 403);
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);

        $data = $request->validate(['amount' => ['required', 'numeric', 'gt:0'], 'note' => ['nullable', 'string', 'max:500']]);
        $entry = $this->closing->confirmRevenue($lead, $request->user(), (int) round($data['amount'] * 100), 'sale', $data['note'] ?? null);
        $this->audit->log('deal_entry.revenue_confirmed', $request->user(), $entry, ['after' => ['amount_minor' => $entry->amount_minor, 'lead' => $lead->uuid]]);

        return ApiResponse::created(['entry' => self::entry($entry->load('lead:id,uuid,full_name', 'project:id,uuid,name'))]);
    }

    public function costs(Request $request, string $uuid)
    {
        abort_unless(Permissions::has($request->user(), 'spend.view'), 403);
        $project = Project::where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $project);

        $rows = DealEntry::query()->where('kind', 'cost')->where('project_id', $project->id)->with('project:id,uuid,name', 'confirmer:id,name')->orderByDesc('occurred_on')->orderByDesc('id')->limit(100)->get();

        return ApiResponse::success(['entries' => $rows->map(fn (DealEntry $e) => self::entry($e))->all()]);
    }

    public function storeCost(Request $request, string $uuid)
    {
        abort_unless(Permissions::has($request->user(), 'spend.view'), 403);
        $project = Project::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $project);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'], 'occurred_on' => ['required', 'date', 'before_or_equal:today'],
            'label' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:500'],
        ]);

        $entry = DealEntry::create([
            'project_id' => $project->id, 'kind' => 'cost', 'amount_minor' => (int) round($data['amount'] * 100), 'occurred_on' => $data['occurred_on'],
            'label' => $data['label'] ?? null, 'note' => $data['note'] ?? null, 'confirmed_by' => $request->user()->id, 'confirmed_at' => now(),
        ]);
        $this->audit->log('deal_entry.cost_confirmed', $request->user(), $entry, ['after' => ['amount_minor' => $entry->amount_minor, 'project' => $project->uuid]]);

        return ApiResponse::created(['entry' => self::entry($entry->load('project:id,uuid,name', 'confirmer:id,name'))]);
    }

    public function destroyCost(Request $request, string $uuid, string $entryUuid)
    {
        abort_unless(Permissions::has($request->user(), 'spend.view'), 403);
        $project = Project::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $project);

        $entry = DealEntry::where('uuid', $entryUuid)->where('project_id', $project->id)->where('kind', 'cost')->firstOrFail();
        $this->audit->log('deal_entry.cost_removed', $request->user(), $entry, ['before' => ['amount_minor' => $entry->amount_minor]]);
        $entry->delete();

        return ApiResponse::success(['removed' => true]);
    }

    /** @return list<array<string,mixed>> */
    public static function steps(Lead $lead): array
    {
        return DealStep::where('lead_id', $lead->id)->with('property:id,uuid,title,code', 'author:id,name')->orderBy('id')->get()->map(fn (DealStep $s) => self::present($s))->all();
    }

    /** @return array<string,mixed> */
    public static function present(DealStep $s): array
    {
        // A hold is moved only by someone who may edit reservations: the screen offers nothing the server would refuse.
        $user = request()->user();
        $mayHold = $user !== null && Permissions::has($user, 'reservations.edit', $s->project_id);

        $moves = match (true) {
            $s->kind === 'offer' && $s->status === 'open' => ['accept', 'reject', 'withdraw'],
            $s->kind === 'booking' && $s->status === 'open' && $mayHold => ['confirm', 'extend', 'cancel'],
            $s->kind === 'booking' && $s->status === 'accepted' && $mayHold => ['close', 'cancel'],
            default => [],
        };

        return [
            'id' => $s->uuid, 'kind' => $s->kind, 'status' => $s->status, 'moves' => $moves,
            'amount' => $s->amount_minor !== null ? $s->amount_minor / 100 : null,
            'valid_until' => $s->valid_until?->toIso8601String(), 'reason' => $s->reason, 'note' => $s->note,
            'decided_at' => $s->decided_at?->toIso8601String(), 'created_at' => $s->created_at?->toIso8601String(),
            'by' => $s->author?->name,
            'property' => $s->property ? ['id' => $s->property->uuid, 'title' => $s->property->title, 'code' => $s->property->code] : null,
        ];
    }

    /** @return array<string,mixed> */
    private static function entry(DealEntry $e): array
    {
        return [
            'id' => $e->uuid, 'kind' => $e->kind, 'amount' => $e->amount_minor / 100, 'occurred_on' => $e->occurred_on->toDateString(),
            'label' => $e->label, 'note' => $e->note, 'confirmed_at' => $e->confirmed_at?->toIso8601String(), 'by' => $e->confirmer?->name,
            'project' => $e->project ? ['id' => $e->project->uuid, 'name' => $e->project->name] : null,
            'lead' => $e->lead ? ['id' => $e->lead->uuid, 'full_name' => $e->lead->full_name] : null,
        ];
    }
}
