<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Agents\AgentConversation;
use App\Domain\Agents\AgentDirectory;
use App\Domain\Agents\Brain\BrainFactory;
use App\Domain\Agents\BriefingNarrator;
use App\Domain\Agents\Briefings;
use App\Domain\Agents\Orchestrator;
use App\Domain\Platform\AiQuota;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentReport;
use App\Models\AgentThread;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Routine;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;

/** The agents, their routines, and what they last said. */
class AgentController extends Controller
{
    public function index(Request $request, AgentDirectory $directory)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);
        $directory->ensure();

        $latest = AgentThread::query()->where('routine', 'daily_analysis')->latest('id')->with('messages')->first();
        $findings = collect($latest?->messages ?? [])->firstWhere('agent', 'analyst')?->data['findings'] ?? [];

        return ApiResponse::success([
            'agents' => Agent::query()->orderBy('id')->get(['key', 'name', 'role', 'is_active']),
            'routines' => Routine::query()->orderBy('id')->get()->map(fn (Routine $r) => [
                'key' => $r->key,
                'agent' => $r->agent,
                'cron' => $r->cron,
                'is_active' => $r->is_active,
                'last_run_at' => $r->last_run_at?->toIso8601String(),
                'last_status' => $r->last_status,
                'last_summary' => $r->last_summary,
            ]),
            'findings' => $findings,
            'analysed_at' => $latest?->created_at?->toIso8601String(),
            'threads' => AgentThread::query()->latest('id')->limit(10)->get()->map(fn (AgentThread $t) => [
                'id' => $t->uuid, 'routine' => $t->routine, 'agent' => $t->agent, 'created_at' => $t->created_at?->toIso8601String(),
            ]),
        ]);
    }

    /** The two explainable reads: who is about to be lost, and what to do first today. Read under the caller's own visibility. */
    public function briefing(Request $request, Briefings $briefings, BriefingNarrator $narrator, string $kind)
    {
        // No export right is asked for: both reads are bounded by what the caller may see (a rep: their own leads).
        $this->refuseProjectLimited($request);
        abort_if($request->user()->isExternal(), 403);

        return ApiResponse::success(['briefing' => match ($kind) {
            'lost-risk' => $narrator->narrate($briefings->lostRisk($request->user())),
            'today' => $this->explainToday($narrator, $briefings->todayPriorities($request->user(), (int) $request->query('limit', 7))),
            'conversion' => $this->explainConversion($narrator, $briefings->conversion($request->user())),
            default => abort(404),
        }]);
    }

    /** One customer's journey, explained from counts and days; a lead this person may not see is not found. */
    public function journey(Request $request, Briefings $briefings, BriefingNarrator $narrator, string $uuid)
    {
        $this->refuseProjectLimited($request);
        abort_if($request->user()->isExternal(), 403);
        $brief = $briefings->journey($request->user(), $uuid) ?? abort(404);
        $f = $brief['facts'];

        return ApiResponse::success(['briefing' => $narrator->explain($brief, 'summarise where one customer stands and what to do next', $f, [['rule' => 'lead', 'count' => $f['activities'], 'list' => "/leads/{$uuid}"]], $f['activities'] + $f['messages_out'] + $f['messages_in'])]);
    }

    private function explainToday(BriefingNarrator $narrator, array $brief): array
    {
        $kinds = collect($brief['items'])->countBy('kind')->all();
        $late = collect($brief['items'])->filter(fn ($i) => ($i['minutes_left'] ?? 1) < 0)->count();
        $sources = collect($kinds)->map(fn ($n, $k) => ['rule' => $k, 'count' => $n, 'list' => '/my-day'])->values()->all();

        return $narrator->explain($brief, 'explain what a rep should do first today', ['queue_total' => $brief['counts']['total'] ?? 0, 'shown_by_kind' => $kinds, 'past_first_contact_target' => $late], $sources, (int) ($brief['counts']['total'] ?? 0));
    }

    private function explainConversion(BriefingNarrator $narrator, array $brief): array
    {
        $sources = array_map(fn ($s) => ['rule' => $s['step'], 'count' => $s['count'], 'list' => null], $brief['steps']);

        return $narrator->explain($brief, 'explain where the sales funnel loses the most leads', ['total_leads' => $brief['total'], 'steps' => $brief['steps'], 'biggest_leak' => $brief['biggest_leak']], $sources, (int) $brief['total']);
    }

    public function run(Request $request, Orchestrator $orchestrator, string $routine)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);
        abort_unless(array_key_exists($routine, AgentDirectory::ROUTINES), 404);

        $thread = $orchestrator->run($routine, $request->user());

        return ApiResponse::success(['thread' => $this->present($thread->load('messages'))]);
    }

    public function thread(Request $request, string $uuid)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);

        return ApiResponse::success(['thread' => $this->present(AgentThread::query()->where('uuid', $uuid)->with('messages')->firstOrFail())]);
    }

    public function reports(Request $request)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);

        return ApiResponse::success([
            'reports' => AgentReport::query()->latest('id')->limit(30)->get()->map(fn (AgentReport $r) => [
                'id' => $r->uuid, 'kind' => $r->kind, 'period_from' => $r->period_from->toDateString(), 'period_to' => $r->period_to->toDateString(),
                'created_at' => $r->created_at?->toIso8601String(), 'totals' => $r->data['totals'] ?? null,
            ]),
        ]);
    }

    public function report(Request $request, string $uuid)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);
        $r = AgentReport::query()->where('uuid', $uuid)->firstOrFail();

        return ApiResponse::success(['report' => [
            'id' => $r->uuid, 'kind' => $r->kind, 'period_from' => $r->period_from->toDateString(), 'period_to' => $r->period_to->toDateString(),
            'created_at' => $r->created_at?->toIso8601String(), 'data' => $r->data,
        ]]);
    }

    // ------------------------------------------------------------- conversation

    public function conversations(Request $request)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);

        return ApiResponse::success(['threads' => AgentThread::query()
            ->whereNull('routine')->where('started_by', $request->user()->id)
            ->latest('id')->limit(30)->get()
            ->map(fn (AgentThread $t) => ['id' => $t->uuid, 'agent' => $t->agent, 'title' => $t->title, 'created_at' => $t->created_at?->toIso8601String()])]);
    }

    public function start(Request $request, AgentConversation $conversation)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);
        $data = $request->validate(['message' => ['required', 'string', 'max:4000'], 'agent' => ['nullable', 'in:'.implode(',', AgentConversation::AGENTS)]]);

        $thread = AgentThread::create([
            'agent' => $data['agent'] ?? 'orchestrator',
            'started_by' => $request->user()->id,
            'title' => mb_substr($data['message'], 0, 120),
        ]);

        $conversation->reply($thread, $request->user(), $data['message'], $data['agent'] ?? null);

        return ApiResponse::created(['thread' => $this->present($thread->load('messages'))]);
    }

    public function say(Request $request, AgentConversation $conversation, string $uuid)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited($request);
        $data = $request->validate(['message' => ['required', 'string', 'max:4000'], 'agent' => ['nullable', 'in:'.implode(',', AgentConversation::AGENTS)]]);

        $thread = AgentThread::query()->where('uuid', $uuid)->where('started_by', $request->user()->id)->firstOrFail();
        $conversation->reply($thread, $request->user(), $data['message'], $data['agent'] ?? null);

        return ApiResponse::success(['thread' => $this->present($thread->load('messages'))]);
    }

    /** Whether the agents can think, and why not — never a silent fallback. */
    public function ai(BrainFactory $brains)
    {
        $this->authorize('export', Lead::class);
        $this->refuseProjectLimited(request());
        $settings = app(TenantContext::class)->get()?->settings;

        return ApiResponse::success([
            'status' => $brains->make()->status(),
            // 'workspace' is a key saved before keys moved to the platform: it keeps working, and nobody can add another.
            'source' => filled($settings?->ai_api_key) ? 'workspace' : (filled(config('services.anthropic.key')) ? 'platform' : null),
            'quota' => filled($settings?->ai_api_key) ? null : app(AiQuota::class)->forWorkspace(app(TenantContext::class)->get()),
            'verified_at' => $settings?->ai_verified_at?->toIso8601String(),
            'last_error' => $settings?->ai_last_error,
            'models' => config('services.anthropic.models'),
        ]);
    }

    public function forgetKey(Request $request, BrainFactory $brains)
    {
        $this->authorize('viewAny', Integration::class);
        app(TenantContext::class)->get()->settings->forceFill(['ai_api_key' => null, 'ai_verified_at' => null, 'ai_last_error' => null])->save();
        app(AuditLogger::class)->log('ai_key.removed', $request->user(), null, []);

        return $this->ai($brains);
    }

    private function present(AgentThread $t): array
    {
        return [
            'id' => $t->uuid,
            'routine' => $t->routine,
            'created_at' => $t->created_at?->toIso8601String(),
            'agent' => $t->agent,
            'title' => $t->title,
            'messages' => $t->messages->map(fn ($m) => ['role' => $m->role, 'agent' => $m->agent, 'content' => $m->content, 'data' => $m->data, 'at' => $m->created_at?->toIso8601String()])->all(),
        ];
    }

    /** These read the whole company: the routines are not built per project, so someone limited to some projects does not get them. */
    private function refuseProjectLimited(Request $request): void
    {
        abort_if($request->user()->isProjectScoped(), 403, 'Your role does not include this.');
    }
}
