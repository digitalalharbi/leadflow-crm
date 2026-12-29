<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\LeadOrigins;
use App\Domain\Tracking\PlatformCapabilities;
use App\Http\Controllers\Controller;
use App\Models\TrackingLink;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;

/**
 * Where the period's leads came from — tracked, named by the source, organic, untraceable, or a paid lead with nothing —
 * and what each source can and cannot tell us. Read-only, for the people who read reports.
 */
class TrackingOriginsController extends Controller
{
    public function __invoke(Request $request)
    {
        $this->authorize('viewAny', TrackingLink::class);
        abort_unless($request->user()->seesAllLeads(), 403);

        $days = in_array((int) $request->input('days', 30), [1, 7, 14, 30, 90], true) ? (int) $request->input('days', 30) : 30;

        return ApiResponse::success((new LeadOrigins)->build(WorkspaceDay::daysAgo($days - 1), now()) + [
            'capabilities' => PlatformCapabilities::matrix(),
            'fields' => PlatformCapabilities::FIELDS,
        ]);
    }
}
