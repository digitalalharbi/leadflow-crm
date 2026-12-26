<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\PipelineOverview;
use App\Domain\Pipeline\PipelineForecast;
use App\Domain\Pipeline\StageDwell;
use App\Domain\Pipeline\WinLossAnalysis;
use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadListResource;
use App\Models\Lead;
use App\Services\AuditLogger;
use App\Services\Leads\LeadQueryBuilder;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Kanban board data. Each column is capped and reports its true total so the
 * board stays fast for a tenant with 50k leads.
 */
class PipelineController extends Controller
{
    public function __construct(private LeadQueryBuilder $queries, private TenantContext $context, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        // A column shows about six cards before it scrolls, so fetching fifty was
        // sending a 200KB payload to render a fraction of it. Twenty-five keeps
        // scrolling smooth at roughly half the bytes; the true total is reported
        // separately, so nothing is hidden from the user.
        $limit = min((int) $request->input('per_column', 25), 100);

        // One grouped count for every column, rather than a count per column.
        $totals = $this->queries->build($request, $request->user())
            ->reorder()
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        // One windowed query for the cards, rather than a query per column.
        $ranked = $this->queries->build($request, $request->user())
            ->reorder()
            ->select('leads.id', DB::raw(
                'row_number() over (partition by leads.status order by leads.score desc, leads.created_at desc) as column_rank'
            ));

        $ids = DB::query()
            ->fromSub($ranked, 'ranked')
            ->where('column_rank', '<=', $limit)
            ->pluck('id');

        $leads = Lead::whereIn('id', $ids)
            ->with(['assignee:id,uuid,name', 'project:id,uuid,name'])
            ->orderByDesc('score')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy(fn (Lead $lead) => $lead->status->value);

        // Stages only. "Invalid" and "no response" are outcomes a lead exits
        // through, not places work waits — a column for either would invite
        // someone to drag a lead into it as though that were progress.
        $columns = collect(LeadStatus::pipeline())->map(fn (LeadStatus $status) => [
            'status' => $status->value,
            'position' => $status->position(),
            'total' => (int) ($totals[$status->value] ?? 0),
            'leads' => LeadListResource::collection($leads->get($status->value, collect())),
        ])->all();

        return ApiResponse::success(['columns' => $columns]);
    }

    /** The pipeline as a picture: funnel, stages, health, classification, watchlists, workload. */
    public function overview(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $leads = $this->queries->build($request, $request->user());

        return ApiResponse::success((new PipelineOverview($leads))->build() + [
            // So a value is never drawn in a currency the screen guessed.
            'currency' => $this->context->get()?->settings?->currency ?? 'SAR',
        ]);
    }

    /** Per open stage: count, entered value, weighted forecast, average age and the stalled leads. */
    public function forecast(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $tenant = $request->user()->tenant;

        return ApiResponse::success((new PipelineForecast($this->queries->build($request, $request->user()), $tenant?->settings))->build() + [
            'currency' => $tenant?->settings?->currency ?? 'SAR',
            // What the workspace itself set, so the screen can tell its own number from a derived one.
            'configured' => (object) PipelineForecast::configured($tenant?->settings),
        ]);
    }

    /** How long leads stay in each open stage: the stays that ended, and the ones still waiting. */
    public function dwell(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        return ApiResponse::success((new StageDwell($this->queries->build($request, $request->user())))->build());
    }

    /** Win rate by source, campaign and owner, and why leads are lost, over the leads that closed. */
    public function winLoss(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        return ApiResponse::success((new WinLossAnalysis($this->queries->build($request, $request->user())))->build());
    }

    /** The workspace's own chance of closing per stage. A null puts the stage back to "from history". */
    public function setProbabilities(Request $request)
    {
        $tenant = $request->user()->tenant;
        $this->authorize('update', $tenant);

        $data = $request->validate([
            'probabilities' => ['required', 'array:'.implode(',', PipelineForecast::STAGES)],
            'probabilities.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $current = PipelineForecast::configured($tenant->settings);

        foreach ($data['probabilities'] as $stage => $value) {
            if ($value === null) {
                unset($current[$stage]);
            } else {
                $current[$stage] = round((float) $value, 1);
            }
        }

        $tenant->settings->update(['stage_probabilities' => $current === [] ? null : $current]);
        $this->audit->log('tenant.settings_updated', $request->user(), $tenant, ['fields' => ['stage_probabilities']]);

        return ApiResponse::success(['configured' => (object) PipelineForecast::configured($tenant->settings->fresh())]);
    }

    /** What an open deal is expected to close for. Null removes it: a missing value is a dash, never a zero. */
    public function setValue(Request $request, string $uuid)
    {
        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $lead);

        abort_if($lead->status->isClosed(), 422, 'A closed lead has its closing value, not an expected one.');

        $data = $request->validate(['expected_value' => ['present', 'nullable', 'numeric', 'min:0', 'max:999999999']]);

        $before = $lead->expected_value_minor;
        $lead->expected_value_minor = $data['expected_value'] === null ? null : (int) round((float) $data['expected_value'] * 100);
        $lead->save();

        if ($before !== $lead->expected_value_minor) {
            $this->audit->log('lead.expected_value_changed', $request->user(), $lead, [
                'lead' => $lead->full_name, 'before' => $before, 'after' => $lead->expected_value_minor,
            ]);
        }

        return ApiResponse::success(['id' => $lead->uuid, 'expected_value' => $lead->expected_value_minor === null ? null : $lead->expected_value_minor / 100]);
    }
}
