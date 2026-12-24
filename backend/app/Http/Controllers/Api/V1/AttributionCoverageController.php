<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Attribution\AttributionCoverage;
use App\Domain\Attribution\AttributionResolver;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\Project;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** Can we say where leads came from — for the workspace, and for one lead with its whole trail. */
class AttributionCoverageController extends Controller
{
    public function coverage(Request $request, AttributionCoverage $coverage)
    {
        $this->authorize('viewAny', Lead::class);
        abort_unless($request->user()->seesAllLeads(), 403);

        $f = $request->validate(['days' => ['nullable', 'integer', 'in:7,14,30,90'], 'project_id' => ['nullable', 'uuid']]);
        $project = isset($f['project_id']) ? Project::query()->where('uuid', $f['project_id'])->firstOrFail() : null;

        return ApiResponse::success($coverage->build((int) ($f['days'] ?? 30), $project?->id));
    }

    /** One lead: the current answer, every earlier version, and the touches behind them. */
    public function lead(Request $request, string $uuid, AttributionResolver $resolver)
    {
        $lead = Lead::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        $versions = LeadAttribution::query()->where('lead_id', $lead->id)->orderByDesc('version')->get();

        return ApiResponse::success([
            'current' => $versions->firstWhere('is_current', true)?->only(['version', 'status', 'basis', 'reason', 'window_days', 'touch_count', 'first_touch', 'credited_touch', 'computed_at']),
            'versions' => $versions->map(fn (LeadAttribution $v) => $v->only(['version', 'status', 'basis', 'reason', 'computed_by', 'computed_at', 'superseded_at']))->all(),
            'touches' => $resolver->resolve($lead)['touches'],
        ]);
    }
}
