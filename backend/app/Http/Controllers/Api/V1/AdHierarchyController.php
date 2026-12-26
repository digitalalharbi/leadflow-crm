<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Campaigns\AdHierarchy;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * The ad hierarchy by the platform's own ids: the rows of one level inside a branch (`source` and the levels above), and
 * one lead's own chain. Always limited to the leads the person may see.
 */
class AdHierarchyController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('export', Lead::class);
        $data = $request->validate([
            'level' => ['required', 'in:'.implode(',', [...AdHierarchy::LEVELS, 'registration'])],
            'hier' => ['nullable', 'array'],
            'hier.*' => ['nullable', 'string', 'max:191'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);
        $user = $request->user();
        $scoped = fn () => Lead::query()->visibleTo($user);
        $hier = $data['hier'] ?? [];

        if ($data['level'] === 'registration') {
            return ApiResponse::success(['level' => 'registration', 'rows' => AdHierarchy::registrations($scoped, $hier)]);
        }

        return ApiResponse::success([
            'level' => $data['level'],
            'rows' => AdHierarchy::rows($scoped, $data['level'], $hier, $data['date_from'] ?? null, $data['date_to'] ?? null),
        ]);
    }

    public function chain(Request $request, string $uuid)
    {
        $lead = Lead::query()->visibleTo($request->user())->where('leads.uuid', $uuid)->firstOrFail();
        $this->authorize('view', $lead);

        return ApiResponse::success(['chain' => AdHierarchy::chain($lead)]);
    }
}
