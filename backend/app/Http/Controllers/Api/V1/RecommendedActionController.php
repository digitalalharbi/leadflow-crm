<?php

namespace App\Http\Controllers\Api\V1;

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

    private function gate(Request $request): void
    {
        abort_unless($request->user()->seesAllLeads() && ! $request->user()->isExternal(), 403);
    }

    private function shape(RecommendedAction $a): array
    {
        return [
            'id' => $a->uuid, 'signal_kind' => $a->signal_kind, 'signal_ref' => $a->signal_ref, 'reason' => $a->reason, 'action' => $a->action,
            'sensitive' => $a->sensitive, 'owner_role' => $a->owner_role, 'owner_user_id' => $a->owner_user_id, 'project_id' => $a->project_id, 'status' => $a->status, 'metric' => $a->metric,
            'baseline' => $a->baseline, 'after' => $a->after, 'measured_at' => $a->measured_at?->toIso8601String(), 'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    public function index(Request $request)
    {
        $this->gate($request);

        return ApiResponse::success(['actions' => RecommendedAction::query()->latest()->limit(100)->get()->map(fn ($a) => $this->shape($a))->all()]);
    }

    public function store(Request $request)
    {
        $this->gate($request);
        $data = $request->validate([
            'signal_kind' => ['required', 'string'], 'signal_ref' => ['nullable', 'string', 'max:64'], 'reason' => ['required', 'string', 'max:1000'],
            'action' => ['required', 'string'], 'metric' => ['required', 'string'], 'owner_role' => ['nullable', 'string'], 'owner_user_id' => ['nullable', 'integer'], 'project_id' => ['nullable', 'integer'],
        ]);
        $a = $this->actions->propose($request->user(), $data);
        $this->audit->log('recommended_action.proposed', $request->user(), $a, ['action' => $a->action, 'sensitive' => $a->sensitive]);

        return ApiResponse::success(['action' => $this->shape($a)], null, 201);
    }

    public function approve(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->actions->approve($request->user(), RecommendedAction::where('uuid', $uuid)->firstOrFail());
        $this->audit->log('recommended_action.approved', $request->user(), $a, ['action' => $a->action, 'sensitive' => $a->sensitive]);

        return ApiResponse::success(['action' => $this->shape($a)]);
    }

    public function execute(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->actions->execute($request->user(), RecommendedAction::where('uuid', $uuid)->firstOrFail());
        $this->audit->log('recommended_action.executed', $request->user(), $a, ['action' => $a->action]);

        return ApiResponse::success(['action' => $this->shape($a)]);
    }

    public function dismiss(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = $this->actions->dismiss($request->user(), RecommendedAction::where('uuid', $uuid)->firstOrFail());

        return ApiResponse::success(['action' => $this->shape($a)]);
    }

    public function measure(Request $request, string $uuid)
    {
        $this->gate($request);
        $a = RecommendedAction::where('uuid', $uuid)->firstOrFail();
        $result = $this->actions->measure($a);

        return ApiResponse::success(['action' => $this->shape($a->refresh()), 'measure' => $result]);
    }
}
