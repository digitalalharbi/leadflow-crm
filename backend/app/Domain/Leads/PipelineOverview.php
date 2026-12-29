<?php

namespace App\Domain\Leads;

use App\Domain\Analytics\LeadFunnel;
use App\Domain\Automation\Thresholds;
use App\Enums\LeadStatus;
use App\Support\WorkspaceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The pipeline as numbers a person can read at a glance.
 *
 * Takes a lead query that already carries the caller's filters and visibility,
 * so a rep sees the pipeline of the leads they may see and a manager the whole
 * tenant — the same scoping as the board, the list and the reports.
 *
 * Three kinds of figure, kept apart on purpose:
 *   funnel   how many leads EVER reached each stage (evidence-based, so a lead
 *            that was booked and then bought still counts as an appointment)
 *   stages   what sits in each stage RIGHT NOW: count, value, age, hot ones
 *   health   open / hot / stalled / response time / value
 */
class PipelineOverview
{
    /** Days with no contact, and nothing scheduled, before an open lead is stalled. */
    public const STALLED_AFTER_DAYS = 3;

    private const FUNNEL = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won'];

    /** What an open lead is likely worth: its stated budget, else the project's starting price. */
    public const VALUE = '(coalesce(leads.budget_max, (select projects.starting_price from projects where projects.id = leads.project_id), 0))';

    private function open(): string
    {
        return self::openSql();
    }

    /** The one definition of "open", for every screen that has to agree on it. */
    public static function openSql(): string
    {
        return "leads.status not in ('".LeadStatus::Won->value."', '".LeadStatus::Lost->value."', '".LeadStatus::Invalid->value."', '".LeadStatus::NoResponse->value."')";
    }

    private function stalled(): string
    {
        return self::stalledSql();
    }

    /**
     * The one definition of "stalled": open, nothing scheduled ahead, and either untouched for `stalled_after_days` or
     * stuck in the same stage for `stalled_stage_factor` times that (a lead worked for weeks without moving is as stuck
     * as one nobody touched). Both lines are the workspace's own, a project's own where it set one; defaults 3 and 3.
     */
    public static function stalledSql(?int $workspaceDays = null): string
    {
        // The project's own line when it has one, else the workspace's, else three days.
        $days = Thresholds::sql('stalled_after_days', $workspaceDays ?? Thresholds::workspace('stalled_after_days'));
        $factor = Thresholds::sql('stalled_stage_factor', Thresholds::workspace('stalled_stage_factor'));

        // The application clock, as LeadCounters reads it: one source of "now" for every rule that is compared with another.
        $now = "('".now()->utc()->format('Y-m-d H:i:s.u')."'::timestamp)";

        return sprintf(
            "(%s and (coalesce(leads.last_contact_at, leads.created_at) < {$now} - (%s * interval '1 day')
                      or coalesce(leads.stage_entered_at, leads.created_at) < {$now} - (%s * %s * interval '1 day'))
              and (leads.next_follow_up_at is null or leads.next_follow_up_at < {$now}))",
            self::openSql(),
            $days,
            $days,
            $factor,
        );
    }

    public function __construct(private Builder $leads) {}

    public function build(): array
    {
        return [
            'health' => $this->health(),
            'funnel' => $this->funnel(),
            'stages' => $this->stages(),
            'classification' => $this->classification(),
            'hot' => $this->watchlist(LeadCounters::rule('hot'), 'leads.score desc'),
            'stalled' => $this->watchlist($this->stalled(), 'coalesce(leads.last_contact_at, leads.created_at) asc'),
            'workload' => $this->workload(),
        ];
    }

    /** Where the leads came from — the platforms, largest first, with the tail folded into one slice. */
    public function sources(int $limit = 5): array
    {
        $rows = $this->base()
            ->selectRaw("coalesce(nullif(leads.platform, ''), 'other') as platform, count(*) as total")
            ->groupBy(DB::raw('1'))
            ->orderByDesc(DB::raw('count(*)'))
            ->get();

        $head = $rows->take($limit);
        $tail = (int) $rows->skip($limit)->sum('total');

        return $head->map(fn ($row) => ['key' => (string) $row->platform, 'count' => (int) $row->total])
            ->when($tail > 0, fn ($c) => $c->push(['key' => 'other', 'count' => $tail]))
            ->values()
            ->all();
    }

    /** Leads per day, zero-filled, so a quiet day is a low point and not a missing one. */
    public function trend(int $days = 30): array
    {
        $from = WorkspaceDay::daysAgo($days - 1);

        $counts = $this->base()
            ->where('leads.created_at', '>=', $from)
            ->selectRaw(WorkspaceDay::sqlDay('leads.created_at').' as day, count(*) as total')
            ->groupBy(DB::raw('1'))
            ->pluck('total', 'day');

        return collect(range(0, $days - 1))->map(function (int $offset) use ($from, $counts) {
            $day = WorkspaceDay::date($from->copy()->addDays($offset));

            return ['date' => $day, 'count' => (int) ($counts[$day] ?? 0)];
        })->all();
    }

    private function base(): Builder
    {
        return (clone $this->leads)->reorder();
    }

    public function health(): array
    {
        $row = $this->base()->selectRaw(sprintf(
            "count(*) as total,
             count(*) filter (where %1\$s) as open,
             count(*) filter (where %4\$s) as hot,
             count(*) filter (where %2\$s) as stalled,
             count(*) filter (where leads.status = 'won') as won,
             coalesce(sum(%3\$s) filter (where %1\$s), 0) as open_value,
             coalesce(sum(leads.deal_value_minor) filter (where leads.status = 'won'), 0) as won_value_minor,
             avg(extract(epoch from (leads.first_attempt_at - leads.created_at))) filter (where leads.history_imported_at is null and leads.first_attempt_at is not null) as response_seconds,
             percentile_cont(0.5) within group (order by extract(epoch from (leads.first_attempt_at - leads.created_at))) filter (where leads.history_imported_at is null and leads.first_attempt_at is not null) as median_response_seconds",
            $this->open(),
            $this->stalled(),
            self::VALUE,
            LeadCounters::rule('hot'),
        ))->first();

        $total = (int) $row->total;

        return [
            'total' => $total,
            'open' => (int) $row->open,
            'hot' => (int) $row->hot,
            'stalled' => (int) $row->stalled,
            'won' => (int) $row->won,
            'open_value' => round((float) $row->open_value, 2),
            'won_value' => round(((int) $row->won_value_minor) / 100, 2),
            'win_rate' => $total > 0 ? round(((int) $row->won) / $total * 100, 1) : null,
            // The same figure the dashboard calls the median: a person's first attempt minus arrival, history imports left out.
            'median_response_seconds' => $row->median_response_seconds !== null ? max(0, (int) round((float) $row->median_response_seconds)) : null,
            'avg_response_seconds' => $row->response_seconds !== null ? (int) round((float) $row->response_seconds) : null,
            'stalled_after_days' => Thresholds::workspace('stalled_after_days'),
        ];
    }

    /** @return array<int, array{key: string, count: int, keep: ?float}> */
    public function funnel(): array
    {
        // One definition of "reached this step" for the leads page, the dashboard and the shared report.
        $reached = LeadFunnel::full($this->base());
        $row = (object) ['new' => $reached['leads'], 'contacted' => $reached['contacted'], 'replied' => $reached['replied'], 'qualified' => $reached['qualified'], 'appointment' => $reached['appointment'], 'negotiation' => $reached['negotiation'], 'won' => $reached['won']];

        $steps = [];
        $previous = null;

        foreach (self::FUNNEL as $key) {
            $count = (int) $row->{$key};
            // Capped at 100: evidence-based counts can disagree by a lead or two
            // (a reply logged on a lead still marked new), and a stage that
            // converts at 103% is a bug report, not an insight.
            $keep = $previous === null ? null : ($previous > 0 ? min(100.0, round($count / $previous * 100, 1)) : null);
            $steps[] = ['key' => $key, 'count' => $count, 'keep' => $keep];
            $previous = $count;
        }

        return $steps;
    }

    /** Where leads sit right now — every column of the board, including the two ends. */
    private function stages(): array
    {
        $rows = $this->base()
            ->select('leads.status')
            ->selectRaw(sprintf(
                'count(*) as total,
                 coalesce(sum(%s), 0) as value,
                 avg(extract(epoch from (now() - leads.created_at))) / 86400 as avg_age_days,
                 count(*) filter (where %s) as hot',
                self::VALUE,
                LeadCounters::rule('hot'),
            ))
            ->groupBy('leads.status')
            ->get()
            ->keyBy(fn ($row) => $row->status instanceof LeadStatus ? $row->status->value : (string) $row->status);

        return collect(LeadStatus::pipeline())->map(function (LeadStatus $status) use ($rows) {
            $row = $rows->get($status->value);

            return [
                'status' => $status->value,
                'total' => (int) ($row->total ?? 0),
                'value' => round((float) ($row->value ?? 0), 2),
                'avg_age_days' => $row ? round((float) $row->avg_age_days, 1) : null,
                'hot' => (int) ($row->hot ?? 0),
            ];
        })->all();
    }

    /** Open leads by classification, zero-filled so a chart always has every slice. */
    public function classification(): array
    {
        $rows = $this->base()
            ->whereRaw($this->open())
            ->selectRaw(LeadClassification::sql().' as class, count(*) as total')
            ->groupBy(DB::raw('1'))
            ->pluck('total', 'class');

        return collect(LeadClassification::values())
            ->map(fn (string $key) => ['key' => $key, 'count' => (int) ($rows[$key] ?? 0)])
            ->all();
    }

    /** The few leads a person should open first, not a table. */
    private function watchlist(string $where, string $order): array
    {
        return $this->base()
            ->whereRaw($where)
            ->with(['assignee:id,uuid,name', 'project:id,uuid,name'])
            ->orderByRaw($order)
            ->limit(5)
            ->get()
            ->map(fn ($lead) => [
                'id' => $lead->uuid,
                'name' => $lead->full_name,
                'status' => $lead->status->value,
                'score' => $lead->score,
                'classification' => LeadClassification::for($lead)['key'],
                'project' => $lead->project?->name,
                'assignee' => $lead->assignee?->name,
                'idle_days' => (int) floor(($lead->last_contact_at ?? $lead->created_at)->diffInDays(now(), true)),
            ])
            ->all();
    }

    /** Open leads per owner — a measure of load, not a league table. */
    private function workload(): array
    {
        return $this->base()
            ->leftJoin('users', 'users.id', '=', 'leads.assigned_to')
            ->whereRaw($this->open())
            ->select([DB::raw("coalesce(users.name, '—') as name"), DB::raw('users.uuid as user_id')])
            ->selectRaw(sprintf(
                "count(*) as open, count(*) filter (where leads.temperature = 'hot') as hot, count(*) filter (where %s) as stalled",
                $this->stalled(),
            ))
            ->groupBy('users.name', 'users.uuid')
            ->orderByDesc(DB::raw('count(*)'))
            ->limit(8)
            ->get()
            ->map(fn ($row) => [
                'user_id' => $row->user_id,
                'name' => (string) $row->name,
                'open' => (int) $row->open,
                'hot' => (int) $row->hot,
                'stalled' => (int) $row->stalled,
            ])
            ->all();
    }
}
