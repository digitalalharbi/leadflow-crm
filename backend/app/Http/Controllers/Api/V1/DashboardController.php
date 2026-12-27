<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Leads\LeadCounters;
use App\Domain\Tracking\PlatformCapabilities;
use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadListResource;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\Analytics\DashboardAnalytics;
use App\Support\ApiResponse;
use App\Support\Uuid;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The first screen. Answers, in one request: how many new leads, who needs
 * following up today, who is late, who is hot, and how the funnel is converting.
 */
class DashboardController extends Controller
{
    public function __construct(private DashboardAnalytics $analytics) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $user = $request->user();

        // All cards share one filtered base query so the numbers always agree.
        $base = fn (): Builder => $this->baseQuery($request);

        $statusCounts = (clone $base())
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $total = (int) $statusCounts->sum();
        $won = (int) ($statusCounts[LeadStatus::Won->value] ?? 0);
        $qualified = (int) ($statusCounts[LeadStatus::Qualified->value] ?? 0);
        $appointments = (int) ($statusCounts[LeadStatus::Appointment->value] ?? 0);

        /*
         * One pass for the remaining lead figures. These were four separate
         * COUNT queries over the same filtered set; aggregate FILTER gets them
         * in a single scan, which matters because this is the most-hit endpoint
         * in the product and the set grows with the tenant.
         */
        $targetMinutes = LeadCounters::targetFor($user);

        // Counted by the same named rules the list filters apply (see LeadCounters), so a card and
        // the list it opens always have the same length.
        $tallies = LeadCounters::tally($base(), ['hot', 'unassigned', 'awaiting_contact', 'new_today'], LeadCounters::timezoneFor($user), $targetMinutes);

        $awaitingQuery = fn () => LeadCounters::apply($base(), 'awaiting_contact', 'UTC', $targetMinutes);

        // Likewise for the follow-up buckets: one grouped query, not three counts.
        $followUpCounts = FollowUp::query()
            ->visibleTo($user)
            ->pending()
            ->selectRaw(
                'count(*) filter (where due_at < ?) as overdue,
                 count(*) filter (where due_at >= ? and due_at <= ?) as due_today',
                [now(), now(), WorkspaceDay::end()],
            )
            ->first();

        return ApiResponse::success([
            'summary' => [
                'total_leads' => $total,
                'new' => (int) ($statusCounts[LeadStatus::New->value] ?? 0),
                'contacted' => (int) ($statusCounts[LeadStatus::Contacted->value] ?? 0),
                'qualified' => $qualified,
                'appointments' => $appointments,
                'won' => $won,
                'lost' => (int) ($statusCounts[LeadStatus::Lost->value] ?? 0),
                // Conversion = won / everything that entered the funnel.
                'conversion_rate' => LeadCounters::rate($won, $total),
                'hot_leads' => $tallies['hot'],
                'unassigned' => $user->seesAllLeads() ? $tallies['unassigned'] : 0,
            ],
            'today' => [
                'new_leads' => $tallies['new_today'],
                'follow_ups_today' => (int) ($followUpCounts->due_today ?? 0),
                'follow_ups_overdue' => (int) ($followUpCounts->overdue ?? 0),
                'appointments' => $appointments,
                'awaiting_first_contact' => $tallies['awaiting_contact'],
                'first_contact_target_minutes' => $targetMinutes,
            ],
            /*
             * Everything the charts need, in the same request as the figures
             * above. Each is one query against the same filtered base, so the
             * whole screen agrees with itself and costs one round trip.
             */
            'funnel' => $this->analytics->funnel($base()),
            'velocity' => $this->analytics->velocity($base()),
            /*
             * Not filtered by the date range, deliberately. A thirty-day line
             * inside a seven-day filter is a thirty-day line; cropping it to
             * the filter would leave four points and call itself a trend.
             */
            'timeline' => $this->analytics->timeline(
                $this->baseQuery($request, withDates: false),
                (int) $request->integer('timeline_days', 30),
            ),
            'quality' => $this->analytics->quality($base()),
            'response_time' => $this->analytics->responseTime($base()),
            'comparison' => $this->analytics->comparison(
                $request,
                fn ($from, $to) => $this->baseQuery($request, withDates: false)
                    ->whereBetween('leads.created_at', [$from, $to]),
            ),
            'charts' => [
                'by_platform' => $this->sourceCount($base()),
                'by_status' => LeadStatus::values() === [] ? [] : collect(LeadStatus::cases())
                    ->map(fn ($s) => [
                        'key' => $s->value,
                        'count' => (int) ($statusCounts[$s->value] ?? 0),
                    ])->values(),
                'by_campaign' => $this->groupCount($base(), 'campaign_name', 8),
                'trend' => $this->dailyTrend($base()),
            ],
            'hot_leads' => LeadListResource::collection(
                LeadCounters::apply($base(), 'hot')
                    ->with(['assignee:id,uuid,name', 'project:id,uuid,name'])
                    ->orderByDesc('score')->limit(5)->get()
            ),
            'awaiting_contact_leads' => LeadListResource::collection(
                $awaitingQuery()
                    ->with(['assignee:id,uuid,name', 'project:id,uuid,name'])
                    ->orderBy('leads.created_at')->limit(5)->get()
            ),
            'overdue_leads' => LeadListResource::collection(
                (clone $base())->overdueFollowUp()
                    ->with(['assignee:id,uuid,name', 'project:id,uuid,name'])
                    ->orderBy('next_follow_up_at')->limit(5)->get()
            ),
            'filters' => [
                'projects' => Project::orderBy('name')->get(['uuid', 'name'])
                    ->map(fn ($p) => ['id' => $p->uuid, 'name' => $p->name])->values(),
                'users' => $user->seesAllLeads()
                    ? User::where('tenant_id', $user->tenant_id)->where('is_active', true)
                        ->orderBy('name')->get(['uuid', 'name'])
                        ->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name])->values()
                    : [],
            ],
        ]);
    }

    /**
     * @param  bool  $withDates  false for the comparison window, which supplies
     *                           its own range — applying the viewed period as
     *                           well intersects the two into nothing, and every
     *                           previous-period figure comes back zero.
     */
    private function baseQuery(Request $request, bool $withDates = true): Builder
    {
        $query = Lead::query()->visibleTo($request->user());

        if ($withDates && $request->filled('date_from')) {
            $query->where('created_at', '>=', WorkspaceDay::startOf($request->date('date_from')->toDateString()));
        }

        if ($withDates && $request->filled('date_to')) {
            $query->where('created_at', '<=', WorkspaceDay::endOf($request->date('date_to')->toDateString()));
        }

        if ($request->filled('project_id')) {
            $query->whereHas('project', fn ($p) => $p->whereIn('uuid', Uuid::onlyValid($request->input('project_id'))));
        }

        if ($request->filled('assigned_to') && $request->user()->seesAllLeads()) {
            $query->whereHas('assignee', fn ($u) => $u->whereIn('uuid', Uuid::onlyValid($request->input('assigned_to'))));
        }

        return $query;
    }

    /**
     * Leads by the source their platform belongs to. The tracking screen reads a lead's platform through the same
     * alias table (snap, facebook, instagram, ...), so the two screens cannot disagree about "Snapchat" because one
     * spelled it differently.
     *
     * @return list<array{key:string,count:int,values:list<string>}> `values` are the spellings behind the count, so its link opens exactly those leads
     */
    private function sourceCount(Builder $query, int $limit = 10): array
    {
        // Aliases of one source (snap, snapchat) are one row, as on the tracking screen. The row keeps the name its
        // leads use most, so the key is the one the platform report and the shared report already print.
        $groups = [];

        $query->reorder()->selectRaw('leads.platform as platform, count(*) as aggregate')->whereNotNull('leads.platform')->groupBy('leads.platform')->get()
            ->each(function ($row) use (&$groups) {
                $source = PlatformCapabilities::sourceOf($row->platform) ?? (string) $row->platform;
                $groups[$source]['total'] = ($groups[$source]['total'] ?? 0) + (int) $row->aggregate;
                $groups[$source]['names'][(string) $row->platform] = (int) $row->aggregate;
            });

        return collect($groups)->map(function (array $g, string $source) {
            // Most used name first; on a tie the canonical name, so the key never depends on row order.
            uksort($g['names'], fn ($a, $b) => [$g['names'][$b], $b === $source] <=> [$g['names'][$a], $a === $source]);

            return ['key' => (string) array_key_first($g['names']), 'count' => $g['total'], 'values' => array_keys($g['names'])];
        })->sortByDesc('count')->take($limit)->values()->all();
    }

    private function groupCount(Builder $query, string $column, int $limit = 10): array
    {
        return $query->select($column, DB::raw('count(*) as aggregate'))
            ->whereNotNull($column)
            ->groupBy($column)
            ->orderByDesc('aggregate')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => ['key' => $row->{$column}, 'count' => (int) $row->aggregate])
            ->all();
    }

    /** Last 14 days of inbound volume, zero-filled so the chart has no gaps. */
    private function dailyTrend(Builder $query): array
    {
        $from = today()->subDays(13);

        $rows = $query->where('created_at', '>=', $from)
            ->select(DB::raw('date(created_at) as day'), DB::raw('count(*) as aggregate'))
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        $series = [];

        for ($i = 0; $i < 14; $i++) {
            $day = $from->copy()->addDays($i)->toDateString();
            $series[] = ['key' => $day, 'count' => (int) ($rows[$day] ?? 0)];
        }

        return $series;
    }
}
