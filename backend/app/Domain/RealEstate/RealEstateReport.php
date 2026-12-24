<?php

namespace App\Domain\RealEstate;

use App\Domain\Analytics\LeadFunnel;
use App\Domain\Leads\LeadCounters;
use App\Domain\Sales\SalesFilters;
use App\Domain\Sales\SalesIntelligence;
use App\Models\DealEntry;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Project;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The real-estate sales report: the same cohort and the same funnel conditions as every other report
 * (`SalesFilters`, `LeadFunnel`), cut the ways a sales floor asks.
 *
 *  - funnel         inbound → … → sale, one SQL pass;
 *  - costs          what one booked visit / visit done / reservation / sale cost, only where spend exists;
 *  - sources        source → qualified, visit, sale (the shared breakdown);
 *  - projects, unit types  the same counts per project and per unit class;
 *  - stage_days     how long customers stayed in each stage (median, with sample size);
 *  - stalled        open customers who have sat in a stage longer than the limit, by stage;
 *  - losses         why customers were lost;
 *  - money          reserved value and realised revenue as separate figures, never one sum. Revenue is a
 *                   won customer's deal value, entered at a confirmed sale; a reservation is never revenue.
 *
 * What a viewer may not see is not computed (`$costs`, `$earnings`), and a figure that cannot be known
 * is null with a reason, never zero.
 */
class RealEstateReport
{
    public const STAGE_ORDER = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'];

    /** @return array<string,mixed> */
    public static function build(SalesFilters $filters, ?float $spend, bool $costs, bool $earnings, int $stallDays = SalesTemplate::DEFAULTS['stall_days']): array
    {
        $cohort = $filters->cohort();
        $funnel = LeadFunnel::full(clone $cohort);

        return [
            'funnel' => $funnel,
            'rates' => [
                'qualification' => LeadCounters::rate($funnel['qualified'], $funnel['leads']),
                'visit_booked' => LeadCounters::rate($funnel['appointment'], $funnel['qualified']),
                'visit_done' => LeadCounters::rate($funnel['visit'], $funnel['appointment']),
                'reservation' => LeadCounters::rate($funnel['reservation'], $funnel['visit']),
                'sale' => LeadCounters::rate($funnel['won'], $funnel['reservation']),
            ],
            'costs' => $costs ? self::costs($funnel, $spend) : null,
            'sources' => SalesIntelligence::breakdown(clone $cohort, 'platform', [], false, $earnings),
            'projects' => self::byProject(clone $cohort, $earnings),
            'unit_types' => self::byUnitType(clone $cohort),
            'stage_days' => self::stageDays(clone $cohort),
            'stalled' => self::stalled(clone $cohort, $stallDays),
            'losses' => SalesIntelligence::lossReasons(clone $cohort),
            'money' => self::money(clone $cohort, $earnings),
            // Absent (not null) for a viewer who may not see money: the key itself would tell a shared report there is revenue.
            ...(($costs || $earnings) ? ['confirmed' => self::confirmed($filters, $funnel, $costs, $earnings)] : []),
            'stall_days' => $stallDays,
        ];
    }

    /**
     * Cost of a step = the period's spend ÷ the customers who reached it. No spend recorded is "no_spend";
     * a step nobody reached is "no_events": neither is a zero.
     *
     * @param  array<string,int>  $funnel
     * @return array<string,array{value:?float, reason:?string}>
     */
    public static function costs(array $funnel, ?float $spend): array
    {
        $out = [];

        foreach (['appointment' => 'visit_booked', 'visit' => 'visit_done', 'reservation' => 'reservation', 'won' => 'sale'] as $step => $key) {
            $out[$key] = match (true) {
                $spend === null || $spend <= 0 => ['value' => null, 'reason' => 'no_spend'],
                ($funnel[$step] ?? 0) === 0 => ['value' => null, 'reason' => 'no_events'],
                default => ['value' => round($spend / $funnel[$step], 2), 'reason' => null],
            };
        }

        return $out;
    }

    /** @param  Builder<Lead>  $cohort @return list<array<string,mixed>> */
    private static function byProject(Builder $cohort, bool $earnings): array
    {
        $rows = (clone $cohort)->toBase()->whereNotNull('leads.project_id')
            ->selectRaw('leads.project_id, '.LeadFunnel::aggregateSelect(['leads', 'qualified', 'appointments', 'visits', 'reservations', 'won']).", coalesce(sum(leads.deal_value_minor) filter (where leads.status = 'won'), 0) as revenue_minor")
            ->groupBy('leads.project_id')->orderByDesc('leads')->limit(20)->get();

        $names = Project::query()->whereIn('id', $rows->pluck('project_id'))->pluck('name', 'id');
        $held = Reservation::query()->whereIn('lead_id', (clone $cohort)->select('leads.id'))->whereIn('status', Reservation::OPEN)
            ->selectRaw('project_id, sum(amount_minor) as held_minor, count(amount_minor) as priced')->groupBy('project_id')->get()->keyBy('project_id');

        return $rows->map(fn ($r) => [
            'name' => $names[$r->project_id] ?? null,
            'leads' => (int) $r->leads, 'qualified' => (int) $r->qualified, 'visits_booked' => (int) $r->appointments, 'visits_done' => (int) $r->visits,
            'reservations' => (int) $r->reservations, 'sales' => (int) $r->won,
            'qualification_rate' => LeadCounters::rate((int) $r->qualified, (int) $r->leads),
            'reserved_value' => $earnings && ($held[$r->project_id]->priced ?? 0) > 0 ? round(((int) $held[$r->project_id]->held_minor) / 100, 2) : null,
            'revenue' => $earnings && (int) $r->won > 0 ? round(((int) $r->revenue_minor) / 100, 2) : null,
        ])->all();
    }

    /** Unit class a customer is looking at: the unit's own class, else its type; "unspecified" when no unit is chosen. */
    private static function byUnitType(Builder $cohort): array
    {
        $rows = (clone $cohort)->toBase()
            ->leftJoin('properties', fn ($j) => $j->on('properties.id', '=', 'leads.interested_property_id')->on('properties.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("coalesce(nullif(properties.unit_type, ''), properties.property_type, 'unspecified') as unit_type, ".LeadFunnel::aggregateSelect(['leads', 'qualified', 'visits', 'reservations', 'won']))
            ->groupByRaw("coalesce(nullif(properties.unit_type, ''), properties.property_type, 'unspecified')")->orderByDesc('leads')->limit(15)->get();

        return $rows->map(fn ($r) => [
            'unit_type' => (string) $r->unit_type, 'leads' => (int) $r->leads, 'qualified' => (int) $r->qualified,
            'visits_done' => (int) $r->visits, 'reservations' => (int) $r->reservations, 'sales' => (int) $r->won,
        ])->all();
    }

    /**
     * Median days a customer spent in each stage, from the stage-change log: the time between entering a
     * stage (the previous change, or arrival) and leaving it. Leads that never left a stage have no
     * duration there yet and are not counted; `n` is how many are.
     *
     * @param  Builder<Lead>  $cohort
     * @return list<array{stage:string, median_days:float, n:int}>
     */
    private static function stageDays(Builder $cohort): array
    {
        $created = (clone $cohort)->toBase()->limit(5000)->pluck('leads.created_at', 'leads.id');

        if ($created->isEmpty()) {
            return [];
        }

        $changes = LeadActivity::query()->where('type', 'status_changed')->whereIn('lead_id', $created->keys())
            ->orderBy('lead_id')->orderBy('id')->get(['lead_id', 'meta', 'created_at'])->groupBy('lead_id');

        $days = [];

        foreach ($changes as $leadId => $rows) {
            $entered = Carbon::parse($created[$leadId]);

            foreach ($rows as $row) {
                $from = $row->meta['from'] ?? null;

                if ($from && in_array($from, self::STAGE_ORDER, true) && $row->created_at->gte($entered)) {
                    $days[$from][] = $entered->diffInSeconds($row->created_at) / 86400;
                }

                $entered = $row->created_at;
            }
        }

        $out = [];

        foreach (self::STAGE_ORDER as $stage) {
            if (! empty($days[$stage])) {
                sort($days[$stage]);
                $n = count($days[$stage]);
                $mid = intdiv($n, 2);
                $median = $n % 2 ? $days[$stage][$mid] : ($days[$stage][$mid - 1] + $days[$stage][$mid]) / 2;
                $out[] = ['stage' => $stage, 'median_days' => round($median, 1), 'n' => $n];
            }
        }

        return $out;
    }

    /** Open customers who have been in their stage longer than `$days`, counted by stage. @param Builder<Lead> $cohort */
    private static function stalled(Builder $cohort, int $days): array
    {
        $rows = (clone $cohort)->toBase()->whereNotIn('leads.status', ['won', 'lost', 'invalid', 'no_response'])
            ->selectRaw('leads.status, count(*) as open, count(*) filter (where coalesce(leads.stage_entered_at, leads.created_at) < ?) as stalled', [now()->subDays($days)])
            ->groupBy('leads.status')->get()->keyBy('status');

        $out = [];

        foreach (self::STAGE_ORDER as $stage) {
            if (isset($rows[$stage])) {
                $out[] = ['stage' => $stage, 'open' => (int) $rows[$stage]->open, 'stalled' => (int) $rows[$stage]->stalled];
            }
        }

        return $out;
    }

    /**
     * Two figures that must never be added or swapped: what is held on open reservations (a promise), and
     * what confirmed sales closed for (revenue). Reservations that ended without a sale are counted apart.
     *
     * @param  Builder<Lead>  $cohort
     * @return array<string,mixed>
     */
    private static function money(Builder $cohort, bool $earnings): array
    {
        $reservations = Reservation::query()->whereIn('lead_id', (clone $cohort)->select('leads.id'))->toBase()
            ->selectRaw("count(*) filter (where status in ('pending','confirmed')) as open, count(amount_minor) filter (where status in ('pending','confirmed')) as priced,
                coalesce(sum(amount_minor) filter (where status in ('pending','confirmed')), 0) as held_minor,
                count(*) filter (where status = 'converted') as converted, count(*) filter (where status in ('cancelled','expired')) as lapsed")->first();

        $won = (clone $cohort)->toBase()->where('leads.status', 'won')
            ->selectRaw('count(*) as won, count(leads.deal_value_minor) as priced, coalesce(sum(leads.deal_value_minor), 0) as revenue_minor')->first();

        return [
            'reservations' => ['open' => (int) $reservations->open, 'converted' => (int) $reservations->converted, 'lapsed' => (int) $reservations->lapsed],
            'reserved_value' => $earnings && (int) $reservations->priced > 0 ? round(((int) $reservations->held_minor) / 100, 2) : null,
            'sales' => (int) $won->won,
            'revenue' => $earnings && (int) $won->priced > 0 ? round(((int) $won->revenue_minor) / 100, 2) : null,
            'unpriced_sales' => (int) $won->won - (int) $won->priced,
        ];
    }

    /**
     * What a person confirmed, apart from everything the report derives: costs entered against the project and the
     * revenue of confirmed sales, by the day they were entered (not by the day the customer arrived). A step's cost
     * is the confirmed cost ÷ the customers who reached it. With nothing confirmed a figure is null with its reason
     * (`no_entries`), never zero. Cost needs the cost permission, revenue the revenue permission.
     *
     * @param  array<string,int>  $funnel
     * @return array<string,array<string,mixed>>
     */
    private static function confirmed(SalesFilters $filters, array $funnel, bool $costs, bool $earnings): array
    {
        $window = fn () => DealEntry::query()->whereBetween('occurred_on', [$filters->from->toDateString(), $filters->to->toDateString()])
            ->when($filters->projectId, fn ($q, $id) => $q->where('project_id', $id));

        $out = [];

        if ($costs) {
            $row = $window()->where('kind', 'cost')->toBase()->selectRaw('count(*) as n, coalesce(sum(amount_minor), 0) as total')->first();
            $total = (int) $row->n > 0 ? round(((int) $row->total) / 100, 2) : null;
            $out['cost'] = ['entries' => (int) $row->n, 'total' => $total, 'reason' => $total === null ? 'no_entries' : null,
                'per' => $total === null ? null : array_map(fn (array $c) => $c['value'], self::costs($funnel, $total))];
        }

        if ($earnings) {
            // A person who sees only their own customers sees only the revenue of those customers.
            $row = $window()->where('kind', 'revenue')->whereIn('lead_id', $filters->scope()->select('leads.id'))->toBase()
                ->selectRaw('count(*) as n, coalesce(sum(amount_minor), 0) as total')->first();
            $total = (int) $row->n > 0 ? round(((int) $row->total) / 100, 2) : null;
            $out['revenue'] = ['entries' => (int) $row->n, 'total' => $total, 'reason' => $total === null ? 'no_entries' : null];
        }

        return $out;
    }
}
