<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\SalesGoal;
use App\Models\SalesTeam;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Monthly sales targets, and how far each has got.
 *
 * What was achieved is counted from the leads each time (won in the month by `won_at`, for the person who holds the lead
 * now; revenue is the deal value entered at closing), never typed in. A manager sets and reads every goal and the team's;
 * a rep reads only their own and can set none. A partner window has no goals at all.
 */
class SalesGoalController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_if($user->isExternal(), 403);

        $month = $this->month($request->query('period'));

        $goals = SalesGoal::query()->with(['user:id,uuid,name', 'team:id,uuid,name'])
            ->where('period', $month->toDateString())
            ->when(! $user->seesAllLeads(), fn ($q) => $q->where(fn ($w) => $w->where('user_id', $user->id)
                ->orWhereIn('sales_team_id', fn ($t) => $t->select('sales_team_id')->from('sales_team_members')->where('user_id', $user->id))))
            ->orderByRaw('user_id is not null')->orderByRaw('sales_team_id is not null')->orderBy('metric')->get();

        return ApiResponse::success([
            'period' => $month->format('Y-m'),
            'goals' => $goals->map(fn (SalesGoal $g) => $this->present($g, $month))->values()->all(),
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        abort_unless($user->seesAllLeads() && ! $user->isExternal(), 403);

        $data = $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'metric' => ['required', 'in:'.implode(',', SalesGoal::METRICS)],
            'user' => ['nullable', 'uuid', 'prohibits:team'],
            'team' => ['nullable', 'uuid'],
            'target' => ['required', 'integer', 'min:1', 'max:999999999'],
        ]);

        $owner = null;
        if (! empty($data['user'])) {
            $owner = User::query()->inWorkspace()->where('uuid', $data['user'])->where('is_active', true)->first();
            abort_if($owner === null, 422, 'That person is not in this workspace.');
        }

        $team = null;
        if (! empty($data['team'])) {
            $team = SalesTeam::query()->where('uuid', $data['team'])->first();
            abort_if($team === null, 422, 'That team is not in this workspace.');
        }

        $month = $this->month($data['period']);
        $goal = SalesGoal::query()->where('period', $month->toDateString())->where('metric', $data['metric'])
            ->when($owner, fn ($q) => $q->where('user_id', $owner->id), fn ($q) => $q->whereNull('user_id'))
            ->when($team, fn ($q) => $q->where('sales_team_id', $team->id), fn ($q) => $q->whereNull('sales_team_id'))->first()
            ?? new SalesGoal(['user_id' => $owner?->id, 'sales_team_id' => $team?->id, 'period' => $month->toDateString(), 'metric' => $data['metric'], 'created_by' => $user->id]);

        $before = $goal->exists ? $goal->target : null;
        $goal->target = $data['target'];
        $goal->save();

        $this->audit->log('sales_goal.set', $user, $goal, ['metric' => $data['metric'], 'from' => $before, 'to' => $data['target']]);

        return ApiResponse::success($this->present($goal->load(['user:id,uuid,name', 'team:id,uuid,name']), $month));
    }

    public function destroy(Request $request, string $uuid)
    {
        $user = $request->user();
        abort_unless($user->seesAllLeads() && ! $user->isExternal(), 403);

        $goal = SalesGoal::query()->where('uuid', $uuid)->firstOrFail();
        $goal->delete();
        $this->audit->log('sales_goal.removed', $user, $goal, ['metric' => $goal->metric]);

        return ApiResponse::success(['removed' => true]);
    }

    private function month(mixed $period): CarbonImmutable
    {
        $tz = config('app.timezone');

        return is_string($period) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)
            ? CarbonImmutable::createFromFormat('Y-m-d', $period.'-01', $tz)->startOfDay()
            : CarbonImmutable::now($tz)->startOfMonth();
    }

    /** @return array<string,mixed> */
    private function present(SalesGoal $goal, CarbonImmutable $month): array
    {
        $end = $month->endOfMonth();
        $won = Lead::query()->reorder()
            ->where('leads.status', LeadStatus::Won->value)
            ->whereBetween('leads.won_at', [$month, $end])
            ->when($goal->user_id, fn ($q) => $q->where('leads.assigned_to', $goal->user_id))
            ->when($goal->sales_team_id, fn ($q) => $q->whereIn('leads.assigned_to', fn ($m) => $m->select('user_id')->from('sales_team_members')->where('sales_team_id', $goal->sales_team_id)));

        $achieved = $goal->metric === 'won'
            ? (int) $won->count()
            : (int) round(((int) $won->sum('leads.deal_value_minor')) / 100);

        $now = CarbonImmutable::now($month->getTimezone());
        $isCurrent = $now->between($month, $end);
        $daysLeft = $isCurrent ? max(0, (int) $now->startOfDay()->diffInDays($end->startOfDay())) + 1 : 0;
        $remaining = max(0, $goal->target - $achieved);
        $elapsed = $isCurrent ? ($now->day / $month->daysInMonth) : ($now->greaterThan($end) ? 1.0 : 0.0);

        return [
            'id' => $goal->uuid,
            'user' => $goal->user ? ['id' => $goal->user->uuid, 'name' => $goal->user->name] : null,
            'team' => $goal->team ? ['id' => $goal->team->uuid, 'name' => $goal->team->name] : null,
            'period' => $month->format('Y-m'),
            'metric' => $goal->metric,
            'target' => $goal->target,
            'achieved' => $achieved,
            'percent' => round($achieved / $goal->target * 100, 1),
            'remaining' => $remaining,
            'days_left' => $daysLeft,
            // Only for the running month: what each remaining day must bring, and whether the pace so far keeps up.
            'needed_per_day' => $isCurrent && $daysLeft > 0 && $remaining > 0 ? round($remaining / $daysLeft, 1) : null,
            'on_pace' => $isCurrent ? ($achieved / $goal->target) >= $elapsed * 0.9 : null,
        ];
    }
}
