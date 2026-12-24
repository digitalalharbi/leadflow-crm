<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\LeadCounters;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadResource;
use App\Models\Lead;
use App\Services\Leads\LeadAssignmentService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The queue of leads nobody owns, and the two ways out of it: a manager distributes them now by the workspace's own
 * strategy, or a person takes one for themselves.
 */
class UnassignedLeadController extends Controller
{
    /** The most one press distributes: the rest stay in the queue and the answer says how many. */
    private const BATCH = 100;

    public function __construct(private readonly LeadAssignmentService $assignment) {}

    /**
     * Distribute now. Manager-only (it is the same call as assigning, in bulk), and it never gives a lead to a person
     * who cannot see its project or is full: what could not be placed stays, with the reason.
     */
    public function distribute(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        abort_unless($request->user()->seesAllLeads(), 403);

        $tenant = $request->user()->tenant;

        $leads = LeadCounters::apply(Lead::query()->reorder(), 'unassigned')
            ->where('leads.status', 'new')
            ->whereNull('leads.history_imported_at')
            ->with(['project:id,uuid,name'])
            ->orderBy('leads.created_at')
            ->limit(self::BATCH)
            ->get();

        $assigned = 0;
        $reasons = [];

        foreach ($leads as $lead) {
            if ($this->assignment->distribute($tenant, $lead, $request->user()) !== null) {
                $assigned++;

                continue;
            }

            $reason = $lead->fresh()?->unassigned_reason ?? 'nobody_available';
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }

        return ApiResponse::success([
            'assigned' => $assigned,
            'left' => array_sum($reasons),
            'reasons' => $reasons,
            'truncated' => $leads->count() >= self::BATCH,
        ]);
    }

    /** A person takes a lead nobody owns. Only if they can see its project, and only if it is still nobody's. */
    public function claim(Request $request, string $uuid)
    {
        $user = $request->user();

        // A window onto the company (client, broker) never works leads; a person of the company takes only what
        // nobody owns, inside a project they can see. The tenant scope and the project scopes already hide the rest.
        abort_if($user->isExternal(), 403);

        $lead = Lead::where('uuid', $uuid)->firstOrFail();
        abort_unless($user->belongsToTenant($lead->tenant_id), 404);

        if (! $user->reaches($lead->project_id)) {
            throw ValidationException::withMessages(['lead' => ['This lead belongs to a project you do not work on.']]);
        }

        if (! $this->assignment->claim($lead, $user, $user)) {
            throw ValidationException::withMessages(['lead' => ['Somebody already took this lead.']]);
        }

        return ApiResponse::success(['lead' => new LeadResource($lead->fresh(['assignee', 'project']))]);
    }
}
