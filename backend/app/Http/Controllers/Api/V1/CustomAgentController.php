<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Actions\ProposalPresenter;
use App\Domain\Agents\AgentToolbox;
use App\Domain\Agents\Custom\CustomAgentGuardrails;
use App\Domain\Agents\Custom\CustomAgentRunner;
use App\Http\Controllers\Controller;
use App\Models\ActionProposal;
use App\Models\CustomAgent;
use App\Models\CustomAgentRun;
use App\Models\Lead;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\WorkspaceDay;
use Illuminate\Http\Request;

/** The agents a workspace wrote: made, changed, paused, run by hand, and what each one did. Administrators write; readers read. */
class CustomAgentController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index()
    {
        $this->authorize('viewAny', CustomAgent::class);

        $today = CustomAgentRun::query()->where('outcome', '!=', 'skipped')->where('created_at', '>=', WorkspaceDay::start())
            ->selectRaw('custom_agent_id, count(*) as n')->groupBy('custom_agent_id')->pluck('n', 'custom_agent_id');

        return ApiResponse::success([
            'agents' => CustomAgent::query()->orderBy('id')->get()->map(fn (CustomAgent $a) => $this->present($a, (int) ($today[$a->id] ?? 0)))->all(),
            'tools' => AgentToolbox::CUSTOM_TOOLS,
            'conditions' => array_keys(CustomAgentGuardrails::CONDITIONS),
            'limits' => ['agents' => CustomAgentGuardrails::MAX_AGENTS, 'daily_runs' => CustomAgentGuardrails::DAILY_RUNS],
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('manage', CustomAgent::class);
        $data = $request->validate(CustomAgentGuardrails::rules());

        $agent = CustomAgent::create(CustomAgentGuardrails::attributes($data) + ['created_by' => $request->user()->id]);
        $this->audit->log('agents.custom_created', $request->user(), $agent, ['name' => $agent->name, 'mode' => $agent->mode, 'tools' => $agent->tools]);

        return ApiResponse::created(['agent' => $this->present($agent, 0)]);
    }

    public function update(Request $request, string $uuid)
    {
        $agent = CustomAgent::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('manage', $agent);
        $data = $request->validate(CustomAgentGuardrails::rules());

        $agent->update(CustomAgentGuardrails::attributes($data, $agent));
        $this->audit->log('agents.custom_updated', $request->user(), $agent, ['name' => $agent->name, 'mode' => $agent->mode, 'tools' => $agent->tools]);

        return ApiResponse::success(['agent' => $this->present($agent, 0)]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $agent = CustomAgent::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('manage', $agent);
        $this->audit->log('agents.custom_deleted', $request->user(), $agent, ['name' => $agent->name]);
        $agent->delete();

        return ApiResponse::success(['deleted' => true]);
    }

    public function pause(Request $request, string $uuid)
    {
        return $this->setPaused($request, $uuid, true);
    }

    public function resume(Request $request, string $uuid)
    {
        return $this->setPaused($request, $uuid, false);
    }

    public function run(Request $request, CustomAgentRunner $runner, string $uuid)
    {
        $agent = CustomAgent::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('manage', $agent);

        return ApiResponse::success(['run' => $this->presentRun($runner->run($agent, 'manual', $request->user()))]);
    }

    public function runs(Request $request, string $uuid)
    {
        $this->authorize('viewAny', CustomAgent::class);
        $agent = CustomAgent::query()->where('uuid', $uuid)->firstOrFail();

        $runs = $agent->runs()->limit(30)->get();

        // The proposals the runs filed, in one query. Only a person who may decide them sees them: the same rule as the
        // approval inbox (`export` on leads) and, for someone limited to some projects, only those projects' campaigns.
        // Deciding itself goes through the inbox's own endpoints, so the server checks the person again there.
        $proposals = collect();

        if ($request->user()->can('export', Lead::class)) {
            $ids = $runs->pluck('proposal_ids')->flatten()->filter()->unique()->values();
            $proposals = $ids->isEmpty() ? collect() : ActionProposal::query()
                ->whereIn('id', $ids)
                ->when($request->user()->isProjectScoped(), fn ($q) => $q->whereHas('campaign'))
                ->with(['campaign', 'adSet', 'ad', 'proposer', 'decider', 'log'])
                ->get()->keyBy('id');
        }

        return ApiResponse::success([
            'runs' => $runs->map(fn (CustomAgentRun $r) => array_merge($this->presentRun($r), [
                'items' => collect($r->proposal_ids ?? [])->map(fn ($id) => $proposals->get($id))->filter()->map(fn (ActionProposal $p) => ProposalPresenter::present($p))->values()->all(),
            ]))->all(),
        ]);
    }

    private function setPaused(Request $request, string $uuid, bool $paused)
    {
        $agent = CustomAgent::query()->where('uuid', $uuid)->firstOrFail();
        $this->authorize('manage', $agent);
        $agent->forceFill(['is_paused' => $paused])->save();
        $this->audit->log($paused ? 'agents.custom_paused' : 'agents.custom_resumed', $request->user(), $agent, ['name' => $agent->name]);

        return ApiResponse::success(['agent' => $this->present($agent, 0)]);
    }

    private function present(CustomAgent $a, int $runsToday): array
    {
        return [
            'id' => $a->uuid, 'name' => $a->name, 'role' => $a->role, 'tools' => $a->tools,
            'trigger' => $a->trigger, 'trigger_config' => $a->trigger_config, 'mode' => $a->mode, 'is_paused' => $a->is_paused,
            'last_run_at' => $a->last_run_at?->toIso8601String(), 'last_outcome' => $a->last_outcome, 'runs_today' => $runsToday, 'retry_at' => $a->retry_at?->toIso8601String(),
        ];
    }

    private function presentRun(CustomAgentRun $r): array
    {
        return [
            'id' => $r->uuid, 'trigger' => $r->trigger, 'outcome' => $r->outcome, 'reason' => $r->reason, 'mode' => $r->mode, 'engine' => $r->engine,
            'findings' => $r->findings, 'proposals' => $r->proposals, 'tools' => $r->tools_used ?? [], 'note' => $r->note,
            'at' => $r->created_at?->toIso8601String(), 'items' => [],
        ];
    }
}
