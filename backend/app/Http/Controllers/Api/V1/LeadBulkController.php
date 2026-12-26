<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\BulkLeadActions;
use App\Domain\Leads\LeadTags;
use App\Enums\LeadStatus;
use App\Enums\LeadTemperature;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCompanyContext;
use App\Jobs\RunLeadBulkOperation;
use App\Models\Lead;
use App\Models\LeadBulkOperation;
use App\Models\LostReason;
use App\Services\AuditLogger;
use App\Services\Leads\LeadQueryBuilder;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * One action on many leads at once — assign, move stage, set temperature, add or remove tags, delete.
 *
 * Nothing here is a shortcut around the single-lead rules: every lead goes through the same policy, the same
 * stage logic and the same history rows as when it is changed by hand, one by one (BulkLeadActions). A lead the
 * person may not touch, or that is not in their workspace, is reported as skipped — never silently changed, and
 * never confirmed to exist. Losing a lead needs its reason, and deleting needs the person's explicit confirmation.
 *
 * Two ways to choose the leads: the ones ticked on the page (up to MAX, applied before the answer), or every lead
 * matching the filters on screen (up to FILTER_MAX, frozen now and applied in the background with progress).
 */
class LeadBulkController extends Controller
{
    public const MAX = 200;

    /** The most leads one "everything that matches" run may cover. */
    public const FILTER_MAX = 5000;

    /** Unfinished background runs one person may have at once. */
    private const MAX_PENDING = 2;

    public function __construct(
        private BulkLeadActions $actions,
        private LeadQueryBuilder $queries,
        private AuditLogger $audit,
    ) {}

    public function __invoke(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $byFilter = $request->input('select') === 'filter';

        $data = $request->validate([
            'action' => ['required', Rule::in(BulkLeadActions::ACTIONS)],
            'select' => ['nullable', Rule::in(['ids', 'filter'])],
            'ids' => [Rule::requiredIf(! $byFilter), 'array', 'min:1', 'max:'.self::MAX],
            'ids.*' => ['uuid', 'distinct'],
            // An empty list of filters is a real choice — every lead — so it must be present, not non-empty.
            'filters' => $byFilter ? ['present', 'array'] : ['nullable', 'array'],
            'assigned_to' => ['nullable', 'uuid'],
            'status' => [Rule::requiredIf(fn () => $request->input('action') === 'status'), Rule::in(LeadStatus::values())],
            // A lost lead must say why — in bulk too, or the Lost Reasons report stops meaning anything.
            'lost_reason_id' => [Rule::requiredIf(fn () => $request->input('action') === 'status' && $request->input('status') === LeadStatus::Lost->value), 'nullable', 'uuid'],
            'lost_note' => ['nullable', 'string', 'max:1000'],
            'temperature' => [Rule::requiredIf(fn () => $request->input('action') === 'temperature'), Rule::in(LeadTemperature::values())],
            'add_tags' => ['nullable', 'array', 'max:'.LeadTags::MAX_PER_LEAD],
            'add_tags.*' => ['string', 'max:'.LeadTags::MAX_LENGTH],
            'remove_tags' => ['nullable', 'array', 'max:'.LeadTags::MAX_PER_LEAD],
            'remove_tags.*' => ['string', 'max:'.LeadTags::MAX_LENGTH],
            'confirm' => ['nullable', 'boolean'],
            // Ask what would happen, change nothing: how many would change and why the rest would not.
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();
        $action = $data['action'];

        if ($request->boolean('dry_run')) {
            return $this->preview($request, $data, $byFilter);
        }

        if ($action === 'delete' && ! $request->boolean('confirm')) {
            throw ValidationException::withMessages(['confirm' => ['Deleting leads needs confirmation.']]);
        }

        if ($action === 'tags' && blank($data['add_tags'] ?? []) && blank($data['remove_tags'] ?? [])) {
            throw ValidationException::withMessages(['add_tags' => ['Name a tag to add or remove.']]);
        }

        // Said once, before anything runs: an unknown reason would otherwise skip every lead one by one.
        if ($action === 'status' && $data['status'] === LeadStatus::Lost->value && ! LostReason::where('uuid', $data['lost_reason_id'])->exists()) {
            throw ValidationException::withMessages(['lost_reason_id' => ['Unknown lost reason.']]);
        }

        $assignee = $action === 'assign' ? $this->actions->assignee($user, $data['assigned_to'] ?? null) : null;

        if ($byFilter) {
            return $this->queue($request, $data);
        }

        $done = [];
        $skipped = [];

        foreach ($data['ids'] as $id) {
            // One lead at a time, as on the lead page. The tenant scope and visibleTo() decide what exists for this
            // person; anything else is "not found", whoever's it is.
            $lead = Lead::query()->visibleTo($user)->where('uuid', $id)->first();

            if (! $lead) {
                $skipped[] = ['id' => $id, 'reason' => 'not_found'];

                continue;
            }

            $outcome = $this->actions->apply($lead, $action, $data, $assignee, $user);

            $outcome === BulkLeadActions::DONE ? $done[] = $id : $skipped[] = ['id' => $id, 'reason' => $outcome];
        }

        if ($done !== []) {
            $this->actions->announce($user);
        }

        $this->audit->log('lead.bulk_'.$action, $user, null, [
            'requested' => count($data['ids']), 'done' => count($done), 'skipped' => count($skipped),
        ] + ($action === 'status' ? ['status' => $data['status']] : []));

        return ApiResponse::success([
            'action' => $action,
            'requested' => count($data['ids']),
            'done' => count($done),
            'done_ids' => $done,
            'skipped' => $skipped,
        ]);
    }

    /** What the action would do to these leads, counted by the same rules as the run and written nowhere. */
    private function preview(Request $request, array $data, bool $byFilter)
    {
        $user = $request->user();
        $assignee = $data['action'] === 'assign' ? $this->actions->assignee($user, $data['assigned_to'] ?? null) : null;

        if ($byFilter) {
            $sub = Request::create('/', 'GET', array_intersect_key((array) $data['filters'], array_flip(DataExportController::LEAD_FILTERS)));
            $sub->setUserResolver(fn () => $user);
            $query = $this->queries->build($sub, $user)->reorder();
            $max = (int) config('leads.bulk_filter_max', self::FILTER_MAX);

            if ((clone $query)->count() > $max) {
                throw ValidationException::withMessages(['filters' => ['Too many leads for one action: narrow the filters to '.$max.' or fewer.']]);
            }

            $leads = $query->orderBy('leads.id')->limit($max)->get();
        } else {
            $leads = Lead::query()->visibleTo($user)->whereIn('uuid', $data['ids'])->get();
        }

        $would = 0;
        $skipped = [];

        foreach ($leads as $lead) {
            $outcome = $this->actions->preview($lead, $data['action'], $data, $assignee, $user);
            $outcome === BulkLeadActions::DONE ? $would++ : $skipped[$outcome] = ($skipped[$outcome] ?? 0) + 1;
        }

        $matched = $leads->count();

        if (! $byFilter && count($data['ids']) > $matched) {
            $skipped['not_found'] = count($data['ids']) - $matched;
        }

        return ApiResponse::success([
            'action' => $data['action'],
            'requested' => $byFilter ? $matched : count($data['ids']),
            'would_change' => $would,
            'would_skip' => (object) $skipped,
        ]);
    }

    /** Every lead matching the filters, frozen now and worked through in the background. */
    private function queue(Request $request, array $data)
    {
        $user = $request->user();

        $pending = LeadBulkOperation::where('user_id', $user->id)->whereIn('status', [LeadBulkOperation::QUEUED, LeadBulkOperation::RUNNING])->count();

        if ($pending >= self::MAX_PENDING) {
            return ApiResponse::error('Wait for your bulk actions in progress to finish.', null, 429);
        }

        // The same filters, the same query as the list on screen — tenant, company, project and ownership limits included.
        $sub = Request::create('/', 'GET', array_intersect_key((array) $data['filters'], array_flip(DataExportController::LEAD_FILTERS)));
        $sub->setUserResolver(fn () => $user);

        $query = $this->queries->build($sub, $user)->reorder();
        $total = (clone $query)->count();

        if ($total === 0) {
            throw ValidationException::withMessages(['filters' => ['No leads match these filters.']]);
        }

        $max = (int) config('leads.bulk_filter_max', self::FILTER_MAX);

        if ($total > $max) {
            throw ValidationException::withMessages(['filters' => ['Too many leads for one action: narrow the filters to '.$max.' or fewer.']]);
        }

        $ids = $query->orderBy('leads.id')->pluck('leads.uuid')->all();

        $params = array_intersect_key($data, array_flip(['assigned_to', 'status', 'lost_reason_id', 'lost_note', 'temperature', 'add_tags', 'remove_tags']));

        $operation = LeadBulkOperation::create([
            'user_id' => $user->id,
            'action' => $data['action'],
            'params' => $params,
            'lead_ids' => $ids,
            'company' => filled($request->header(ResolveCompanyContext::HEADER)) ? (string) $request->header(ResolveCompanyContext::HEADER) : null,
            'status' => LeadBulkOperation::QUEUED,
            'total' => count($ids),
        ]);

        $this->audit->log('lead.bulk_'.$data['action'].'_queued', $user, null, ['total' => count($ids)]);

        RunLeadBulkOperation::dispatch($operation->id, $operation->tenant_id);

        return ApiResponse::created(['operation' => $this->present($operation->fresh())]);
    }

    /** Progress of a background run — only for the person who started it. */
    public function show(Request $request, string $uuid)
    {
        $operation = LeadBulkOperation::where('uuid', $uuid)->where('user_id', $request->user()->id)->firstOrFail();

        return ApiResponse::success(['operation' => $this->present($operation)]);
    }

    private function present(LeadBulkOperation $op): array
    {
        return [
            'id' => $op->uuid,
            'action' => $op->action,
            'status' => $op->status,
            'total' => $op->total,
            'processed' => $op->processed,
            'done' => $op->done,
            'skipped' => (object) ($op->skipped ?? []),
            'error' => $op->error,
            'finished_at' => $op->finished_at?->toIso8601String(),
        ];
    }
}
