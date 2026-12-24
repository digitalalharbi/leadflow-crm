<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Tracking\DestinationGuard;
use App\Http\Controllers\Controller;
use App\Models\TrackingApprovedHost;
use App\Models\TrackingLink;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The web hosts a workspace's links may send people to. Adding one is a manager's call: it widens where printed links can lead. */
class TrackingApprovedHostController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index()
    {
        $this->authorize('viewAny', TrackingLink::class);

        return ApiResponse::success(['hosts' => TrackingApprovedHost::query()->orderBy('host')->get(['id', 'host', 'created_at'])]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', TrackingLink::class);

        $raw = (string) $request->validate(['host' => ['required', 'string', 'max:190']])['host'];
        // A pasted address is welcome; only its host is kept.
        $host = strtolower((string) (parse_url(str_contains($raw, '://') ? $raw : 'https://'.$raw, PHP_URL_HOST) ?: ''));

        if ($host === '' || ! DestinationGuard::hostIsPublic($host) || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            throw ValidationException::withMessages(['host' => 'This host cannot be approved.']);
        }

        $row = TrackingApprovedHost::firstOrCreate(['host' => $host], ['created_by' => $request->user()->id]);
        $this->audit->log('tracking_host.approved', $request->user(), $row, ['after' => ['host' => $host]]);

        return ApiResponse::created(['host' => $row->only(['id', 'host', 'created_at'])]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorize('create', TrackingLink::class);

        $row = TrackingApprovedHost::findOrFail($id);
        $this->audit->log('tracking_host.removed', $request->user(), $row, ['before' => ['host' => $row->host]]);
        $row->delete();

        return ApiResponse::success(null, 'Host removed.');
    }
}
