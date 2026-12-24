<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\WslaEvent;
use App\Services\AuditLogger;
use App\Services\Whatsapp\Wsla\WslaPipeline;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * WhatsApp messages that fit more than one of a person's opportunities and had nothing saying which. A manager places each on the
 * right one; until then it is on this list and on no lead, and is counted nowhere as a reply.
 *
 * Tenant isolation: every query here runs under the signed-in user's workspace scope, so another workspace's waiting message is
 * not found even by its uuid.
 */
class WslaAssignmentsController extends Controller
{
    public function __construct(private WslaPipeline $pipeline, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->guard($request);

        $rows = WslaEvent::query()->where('outcome', WslaEvent::NEEDS_ASSIGNMENT)->latest('id')->limit(100)->get();
        $leads = Lead::query()->with('project:id,uuid,name', 'assignee:id,uuid,name')
            ->whereIn('id', $rows->flatMap(fn (WslaEvent $r) => (array) $r->candidate_lead_ids)->unique()->values())->get()->keyBy('id');

        return ApiResponse::success([
            'items' => $rows->map(fn (WslaEvent $r) => [
                'id' => $r->uuid,
                'received_at' => $r->created_at?->toIso8601String(),
                'text' => $r->getRawOriginal('body'),
                'message_type' => $r->message_type,
                'opportunities' => collect((array) $r->candidate_lead_ids)->map(fn ($id) => $leads->get($id))->filter()->map(fn (Lead $l) => [
                    'id' => $l->uuid, 'name' => $l->full_name, 'project' => $l->project?->name, 'status' => $l->status?->value, 'owner' => $l->assignee?->name,
                ])->values(),
            ])->values(),
            'count' => $rows->count(),
        ]);
    }

    public function assign(Request $request, string $uuid)
    {
        $this->guard($request);

        $data = $request->validate(['lead_id' => ['required', 'uuid']]);

        $row = WslaEvent::query()->where('uuid', $uuid)->where('outcome', WslaEvent::NEEDS_ASSIGNMENT)->firstOrFail();
        $lead = Lead::query()->where('uuid', $data['lead_id'])->firstOrFail();

        if (! $this->pipeline->assign($row, $lead, $request->user())) {
            return ApiResponse::error('This message cannot be placed on that opportunity.', null, 422);
        }

        $this->audit->log('wsla.message_assigned', $request->user(), $lead);

        return ApiResponse::success(['assigned' => true]);
    }

    private function guard(Request $request): void
    {
        $user = $request->user();

        abort_if($user->isExternal() || ! $user->seesAllLeads(), 403, 'Your role does not include this.');
    }
}
