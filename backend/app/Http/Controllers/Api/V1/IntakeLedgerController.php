<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Intake\IntakeSummary;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TrackingLink;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** What arrived, what was filed, what is waiting for someone to map it. Never the raw payload. */
class IntakeLedgerController extends Controller
{
    public function __invoke(Request $request, IntakeSummary $summary)
    {
        $this->authorize('viewAny', TrackingLink::class);
        // Intake is the workspace's door, not one rep's leads.
        abort_unless($request->user()->seesAllLeads(), 403);

        $f = $request->validate(['days' => ['nullable', 'integer', 'in:1,7,14,30,90'], 'project_id' => ['nullable', 'uuid']]);
        // Resolved under the tenant and project scopes: a foreign or hidden project is simply not found.
        $project = isset($f['project_id']) ? Project::query()->where('uuid', $f['project_id'])->firstOrFail() : null;

        return ApiResponse::success($summary->build((int) ($f['days'] ?? 7), $project?->id));
    }
}
