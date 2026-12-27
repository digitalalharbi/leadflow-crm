<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Insights\RecommendationEvidence;
use App\Domain\Insights\RecommendationImpact;
use App\Domain\Insights\RecommendedActions;
use App\Http\Controllers\Controller;
use App\Models\RecommendedAction;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/** The recommended actions of the workspace: from the signal that raised them to the measured change after. */
class RecommendedActionController extends Controller
{
    public function __construct(private RecommendedActions $actions, private AuditLogger $audit) {}

    private function gate(Request $request, ?string $action = null): void
    {
        abort_unless($action === null
            ? ($request->user()->seesAllLeads() && ! $request->user()->isExternal()) || Permissions::has($request->user(), 'integrations.edit')
            : RecommendedActions::mayHandle($request->user(), $action), 403);
    }

    private function find(Request $request, string $uuid): RecommendedAction
    {
        $a = RecommendedAction::where('uuid', $uuid)->firstOrFail();
        $this->gate($request, $a->action);

        return $a;
    }

    private function shape(RecommendedAction $a): array
    {
        return [
            'id' => $a->uuid, 'signal_kind' => $a->signal_kind, 'signal_ref' => $a->signal_ref, 'reason' => $a->reason, 'action' => $a->action,
            'sensitive' => $a->sensitive, 'owner_role' => $a->owner_role, 'owner_user_id' => $a->owner_user_id, 'project_id' => $a->project_id, 'scope_kind' => $a->scope_kind, 'scope_ref' => $a->scope_ref, 'status' => $a->status, 'metric' => $a->metric,
            'baseline' => $a->baseline, 'after' => $a->after, 'improved' => RecommendedActions::improved($a), 'measured_at' => $a->measured_at?->toIso8601String(), 'created_at' => $a->created_at?->toIso8601String(),
            'why' => app(RecommendationEvidence::class)->for($a),
        ];
    }

    public function index(Request $request)
    {
        $this->gate($request);

        return ApiResponse::success(['actions' => RecommendedAction::query()->latest()->limit(100)->get()->filter(fn ($a) => RecommendedActions::mayHandle($request->user(), $a->action))->values()->map(fn ($a) => $this->shape($a))->all()]);
    }

    /** Take-up, carry-out and the way the figure moved after, never claiming the action caused it. */
    public function impact(Request $request)
    {
        $this->gate($request);

        return ApiResponse::success(['impact' => app(RecommendationImpact::class)->summary($request->user())]);
    }

    public function store(Request $request)
    {
        $this->gate($request);
        $data = $request->validate([
            'signal_kind' => ['required', 'string'], 'signal_ref' => ['nullable', 'string', 'max:64'], 'reason' => ['required', 'string', 'max:1000'],
            'action' => ['required', 'string'], 'metric' => ['nullable', 'string'], 'owner_role' => ['nullable', 'string'], 'owner_user_id' => ['nullable', 'integer'], 'project_id' => ['nullable', 'integer'], 'scope_kind' => ['nullable', 'string'], 'scope_ref' => ['nullable', 'string', 'max:190'],
        ]);
        $this->gate($request, $data['action']);
        $a = $this->actions->propose($request->user(), $data);
        $this->audit->log('recommended_action.proposed', $request->user(), $a, ['action' => $a->action, 'sensitive' => $a->sensitive]);

        return ApiResponse::success(['action' => $this->shape($a)], null, 201);
    }

    public function approve(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->actions->approve($request->user(), $this->find($request, $uuid));
        $this->audit->log('recommended_action.approved', $request->user(), $a, ['action' => $a->action, 'sensitive' => $a->sensitive]);

        return ApiResponse::success(['action' => $this->shape($a)]);
    }

    public function execute(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->actions->execute($request->user(), $this->find($request, $uuid));
        $this->audit->log('recommended_action.executed', $request->user(), $a, ['action' => $a->action]);

        return ApiResponse::success(['action' => $this->shape($a)]);
    }

    public function dismiss(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->actions->dismiss($request->user(), $this->find($request, $uuid));

        return ApiResponse::success(['action' => $this->shape($a)]);
    }

    public function measure(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->find($request, $uuid);
        $result = $this->actions->measure($a);

        return ApiResponse::success(['action' => $this->shape($a->refresh()), 'measure' => $result]);
    }
}
