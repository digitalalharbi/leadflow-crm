<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\LeadCounters;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * How loaded each person is: open leads, stalled, overdue, and their share of the team's open work. Every figure is a
 * LeadCounters rule over the leads the caller may see, so a number opens exactly the people it counted. Only someone
 * who sees every lead reads colleagues' load; a rep is refused rather than shown a partial team.
 */
class SalesCapacityController extends Controller
{
    private const KEYS = ['open', 'stalled', 'overdue'];

    /** Fewer hand-outs than this in the period say nothing about fairness. */
    private const MIN_FOR_VERDICT = 10;

    /** A person's share may differ from what their weight says by this many points before it is called uneven. */
    private const FAIR_GAP_POINTS = 15.0;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);
        $user = $request->user();
        abort_unless($user->seesAllLeads() && ! $user->isExternal(), 403);

        $data = $request->validate(['project' => ['sometimes', 'nullable', 'uuid']]);
        $project = ! empty($data['project']) ? Project::where('uuid', $data['project'])->firstOrFail() : null;

        $scoped = fn () => Lead::query()->visibleTo($user)->when($project, fn ($q) => $q->where('leads.project_id', $project->id));
        $tz = LeadCounters::timezoneFor($user);

        $counts = [];
        foreach (self::KEYS as $key) {
            $counts[$key] = LeadCounters::apply($scoped(), $key, $tz)->reorder()
                ->selectRaw('leads.assigned_to as owner, count(*) as total')->groupBy('leads.assigned_to')
                ->toBase()->pluck('total', 'owner')->map(fn ($n) => (int) $n)->all();
        }

        $people = User::query()->where('tenant_id', $user->tenant_id)->where('is_active', true)
            ->whereIn('role', [Role::Sales->value, Role::Manager->value])->orderBy('name')->get(['id', 'uuid', 'name', 'role', 'assignment_weight']);

        // Who received what, over a period, against what each person's weight says they should: the proof of a fair hand-out.
        $days = 30;
        $since = now()->subDays($days)->toDateString();
        $received = LeadCounters::receivedSince($scoped(), $since)->reorder()
            ->selectRaw('leads.assigned_to as owner, count(*) as total')->groupBy('leads.assigned_to')
            ->toBase()->pluck('total', 'owner')->map(fn ($n) => (int) $n)->all();
        $receivedTotal = (int) $people->sum(fn (User $p) => $received[$p->id] ?? 0);
        $weightTotal = max(1, (int) $people->sum(fn (User $p) => $p->assignmentWeight()));

        $teamOpen = (int) $people->sum(fn (User $p) => $counts['open'][$p->id] ?? 0);
        $rows = $people->map(function (User $p) use ($counts, $teamOpen, $received, $receivedTotal, $weightTotal) {
            $open = $counts['open'][$p->id] ?? 0;
            $got = $received[$p->id] ?? 0;
            $expected = round($p->assignmentWeight() / $weightTotal * 100, 1);
            $actual = $receivedTotal > 0 ? round($got / $receivedTotal * 100, 1) : null;

            return [
                'user' => ['id' => $p->uuid, 'name' => $p->name, 'role' => $p->role->value],
                'open' => $open,
                'stalled' => $counts['stalled'][$p->id] ?? 0,
                'overdue' => $counts['overdue'][$p->id] ?? 0,
                'share' => $teamOpen > 0 ? round($open / $teamOpen * 100, 1) : null,
                'weight' => $p->assignmentWeight(),
                'received' => $got,
                'received_share' => $actual,
                'expected_share' => $expected,
                'gap' => $actual === null ? null : round($actual - $expected, 1),
            ];
        })->values();

        $sorted = $rows->pluck('open')->sort()->values();
        $median = $sorted->isEmpty() ? null : (float) ($sorted->count() % 2 ? $sorted[intdiv($sorted->count(), 2)] : ($sorted[$sorted->count() / 2 - 1] + $sorted[$sorted->count() / 2]) / 2);

        return ApiResponse::success([
            'people' => $rows,
            'unassigned' => (int) (LeadCounters::apply($scoped(), 'open', $tz)->whereNull('leads.assigned_to')->count()),
            'team' => ['open' => $teamOpen, 'median_open' => $median],
            // `balanced` is null until there is enough to say anything: a handful of leads proves nothing either way.
            'fairness' => [
                'days' => $days,
                'since' => $since,
                'received' => $receivedTotal,
                'widest_gap' => $receivedTotal >= self::MIN_FOR_VERDICT ? (float) $rows->max(fn ($r) => abs((float) $r['gap'])) : null,
                'balanced' => $receivedTotal >= self::MIN_FOR_VERDICT ? $rows->every(fn ($r) => abs((float) $r['gap']) <= self::FAIR_GAP_POINTS) : null,
            ],
        ]);
    }
}
