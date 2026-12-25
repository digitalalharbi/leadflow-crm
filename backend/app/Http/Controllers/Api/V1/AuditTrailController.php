<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** "Who moved that?" — one list of what people and automation changed, newest first. */
class AuditTrailController extends Controller
{
    public function __invoke(Request $request, AuditTrail $trail)
    {
        // The trail is the whole company's: someone limited to some projects does not read it.
        abort_if($request->user()->isProjectScoped(), 403, 'Your role does not include this.');

        abort_unless($request->user()->isAdmin() || $request->user()->isManager() || $request->user()->usesMatrix(), 403);

        $f = $request->validate([
            'category' => ['nullable', Rule::in(AuditTrail::CATEGORIES)],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'actor' => ['nullable', 'uuid'],
            'source' => ['nullable', Rule::in(['user', 'automation', 'system'])],
            // A day (2026-12-20) or a month (2026-12) of the activity chart.
            'bucket' => ['nullable', 'regex:/^\d{4}-\d{2}(-\d{2})?$/'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:300'],
        ]);

        $days = (int) ($f['days'] ?? 30);
        $window = ['from' => now()->subDays($days)->startOfDay()];
        $filters = $window + [
            'category' => $f['category'] ?? null,
            'source' => $f['source'] ?? null,
            'bucket' => $f['bucket'] ?? null,
            // An actor of another workspace resolves to nothing here (users are tenant-scoped), so it filters to no rows.
            'actor' => isset($f['actor']) ? (User::where('uuid', $f['actor'])->value('id') ?? -1) : null,
        ];

        return ApiResponse::success([
            'entries' => $trail->entries($filters, (int) ($f['limit'] ?? 100)),
            // Counted over the whole window in the database, not over the rows above.
            'summary' => $trail->summary($window, $days > 90, $filters),
            'categories' => AuditTrail::CATEGORIES,
        ]);
    }
}
