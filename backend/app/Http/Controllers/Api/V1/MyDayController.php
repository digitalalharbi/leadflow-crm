<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Work\MyDay;
use App\Domain\Work\TeamHealth;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class MyDayController extends Controller
{
    public function __construct(private readonly MyDay $day) {}

    /** The signed-in person's own day: leads assigned to them, in the order to work them. */
    public function show(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $filters = $request->validate([
            'project' => ['sometimes', 'nullable', 'uuid'],
            'owner' => ['sometimes', 'nullable', 'uuid'],
            'priority' => ['sometimes', 'boolean'],
        ]);

        return ApiResponse::success($this->day->board($request->user(), $filters));
    }

    /** The few customers who cost the most to leave, over every lead this person may see. */
    public function risk(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:20']]);

        return ApiResponse::success($this->day->risk($request->user(), (int) ($data['limit'] ?? 5)));
    }

    /** Every person's queue health. Only for those who see every lead: a rep has no business reading a colleague's day. */
    public function team(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        abort_unless($request->user()->seesAllLeads(), 403);

        return ApiResponse::success($this->day->team($request->user()));
    }

    /** The decisions a manager owes the team, counted over everything they may see. */
    public function health(Request $request, TeamHealth $health)
    {
        $this->authorize('viewAny', Lead::class);
        abort_unless($request->user()->seesAllLeads(), 403);

        return ApiResponse::success($health->summary($request->user()) + ['can_change_rules' => $request->user()->can('update', $request->user()->tenant)]);
    }

    /** Approved bulk close of old automated follow-ups. `confirm` must be true: the screen asks first. */
    public function closeAutomated(Request $request, TeamHealth $health)
    {
        $this->authorize('viewAny', Lead::class);
        abort_unless($request->user()->seesAllLeads(), 403);
        $data = $request->validate(['confirm' => ['required', 'accepted'], 'older_than_days' => ['required', 'integer', 'min:7', 'max:3650']]);

        return ApiResponse::success($health->closeAutomated($request->user(), (int) $data['older_than_days']));
    }

    /** Approved hand-over of the leads owned by people who never signed in. */
    public function reassignIdle(Request $request, TeamHealth $health)
    {
        $this->authorize('viewAny', Lead::class);
        abort_unless($request->user()->seesAllLeads(), 403);
        $data = $request->validate(['confirm' => ['required', 'accepted'], 'to' => ['required', 'uuid']]);

        $to = User::query()->where('tenant_id', $request->user()->tenant_id)->where('uuid', $data['to'])->where('is_active', true)->whereNotNull('last_login_at')->firstOrFail();

        return ApiResponse::success($health->reassignIdle($request->user(), $to));
    }
}
