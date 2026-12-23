<?php

namespace App\Domain\Reports;

use App\Domain\Analytics\SourceAttribution;
use App\Domain\Campaigns\CampaignMetrics;
use App\Domain\Campaigns\QualityBreakdown;
use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\Project;
use Carbon\CarbonInterface;

/**
 * The payloads of the two report sections that answer "what did the spend become?": `quality` (lead quality along the
 * whole chain, at one level) and `marketing_sales` (the same story grouped by platform, project or company, plus every
 * lead by the platform it came from).
 *
 * One builder for the analytics screen, a live link and a saved report, so a figure is the same in all three. Numbers
 * come from `LeadFunnel` (through `QualityBreakdown` and `CampaignMetrics`) and rates from `LeadCounters::rate`, each from
 * its own base. A figure nobody measured is `null` (a dash on the page), never zero. Money leaves here, on the server:
 * cost figures only with the cost section, revenue and the return only with the revenue section.
 */
final class AnalyticsBoards
{
    public const GROUPS = ['platform', 'project', 'company'];

    /** What each stage cost is spend over the stage's own count; these are the stages a row carries. */
    private const STAGES = ['leads', 'valid', 'engaged', 'qualified', 'appointments', 'won'];

    private const COST_KEYS = ['spend', 'cpl', 'cpql', 'cac', 'cost_per_stage'];

    private const REVENUE_KEYS = ['revenue', 'revenue_per_lead'];

    /**
     * @param  array{platforms?: list<string>, project_id?: int|null, owner?: int|null, partner_id?: int|null}  $filters
     * @param  list<string>|null  $metrics  the figures the owner kept on this component; null = all
     * @return array<string,mixed>
     */
    public static function quality(CarbonInterface $from, CarbonInterface $to, ?CarbonInterface $prevFrom, ?CarbonInterface $prevTo, string $level, array $filters, bool $money, bool $earnings, ?array $metrics): array
    {
        $level = in_array($level, QualityBreakdown::LEVELS, true) ? $level : 'source';
        $rows = (new QualityBreakdown(null, $from, $to, $filters))->rows($level);
        $before = $prevFrom !== null && $prevTo !== null ? (new QualityBreakdown(null, $prevFrom, $prevTo, $filters))->rows($level) : null;

        $totals = self::totals($rows);

        return self::strip([
            'level' => $level,
            'rows' => $rows,
            'totals' => $totals,
            'previous_totals' => $before === null ? null : self::totals($before),
        ], $money, $earnings, $metrics);
    }

    /**
     * @param  array{platforms?: list<string>, project_id?: int|null, owner?: int|null, partner_id?: int|null}  $filters
     * @param  list<string>|null  $metrics
     * @return array<string,mixed>
     */
    public static function marketingSales(CarbonInterface $from, CarbonInterface $to, ?CarbonInterface $prevFrom, ?CarbonInterface $prevTo, string $group, array $filters, bool $money, bool $earnings, ?array $metrics): array
    {
        $group = in_array($group, self::GROUPS, true) ? $group : 'platform';
        // Spend belongs to a campaign, never to a person: with one person chosen the campaign basis does not exist.
        $byPerson = ($filters['owner'] ?? null) !== null;
        $leads = fn (CarbonInterface $a, CarbonInterface $b) => fn () => Lead::query()->reorder()->whereBetween('leads.created_at', [$a, $b])
            ->when($filters['platforms'] ?? [], fn ($q, $p) => $q->whereIn('leads.platform', $p))
            ->when($filters['project_id'] ?? null, fn ($q, $id) => $q->where('leads.project_id', $id))
            ->when($filters['partner_id'] ?? null, fn ($q, $id) => $q->where('leads.partner_id', $id))
            ->when($filters['owner'] ?? null, fn ($q, $id) => $q->where('leads.assigned_to', $id));

        $campaigns = $byPerson ? null : self::campaignBasis($from, $to, $group, $filters);
        $before = $byPerson || $prevFrom === null || $prevTo === null ? null : self::campaignBasis($prevFrom, $prevTo, $group, $filters);
        $sources = SourceAttribution::over($leads($from, $to));

        return self::strip([
            'group' => $group,
            'basis' => ['synced_campaigns' => $campaigns['count'] ?? 0, 'campaign_basis_available' => ($campaigns['count'] ?? 0) > 0, 'by_person' => $byPerson],
            'rows' => $campaigns['rows'] ?? [],
            'totals' => $campaigns['totals'] ?? null,
            'previous_totals' => $before['totals'] ?? null,
            'sources' => [
                'rows' => $sources['rows'],
                'totals' => $sources['totals'],
                'previous_totals' => $prevFrom !== null && $prevTo !== null ? SourceAttribution::over($leads($prevFrom, $prevTo))['totals'] : null,
            ],
        ], $money, $earnings, $metrics);
    }

    /**
     * The campaigns the ad accounts synced, grouped; every group is the sum of its campaigns, so the holding's figure and the
     * campaign's cannot disagree.
     *
     * @param  array{platforms?: list<string>, project_id?: int|null}  $filters
     * @return array{count:int, rows:list<array<string,mixed>>, totals:array<string,mixed>}
     */
    public static function campaignBasis(CarbonInterface $from, CarbonInterface $to, string $group, array $filters = []): array
    {
        $metrics = new CampaignMetrics(null, $from, $to);
        $platforms = $filters['platforms'] ?? [];
        $rows = collect($metrics->rows(array_filter(['project_id' => $filters['project_id'] ?? null])))
            ->when($platforms !== [], fn ($c) => $c->filter(fn (array $r) => in_array((string) $r['platform'], $platforms, true)));
        $projects = $group === 'company' ? Project::query()->with('company:id,uuid,name')->get(['id', 'uuid', 'name', 'company_id'])->keyBy('uuid') : collect();

        $key = fn (array $r) => match ($group) {
            'platform' => [$r['platform'], null],
            'project' => [$r['project']['id'] ?? '—', $r['project']['name'] ?? null],
            'company' => [$projects->get($r['project']['id'] ?? '')?->company?->uuid ?? '—', $projects->get($r['project']['id'] ?? '')?->company?->name],
        };

        $groups = $rows->groupBy(fn ($r) => $key($r)[0])->map(fn ($g, $id) => ['key' => (string) $id, 'name' => $key($g->first())[1]] + self::row($metrics->totals($g->all())))
            ->sortByDesc('qualified')->values()->all();

        return ['count' => $rows->count(), 'rows' => $groups, 'totals' => self::row($metrics->totals($rows->all()))];
    }

    /** The figures a group carries, nothing else (the engine's own bookkeeping stays out of the payload). @return array<string,mixed> */
    private static function row(array $t): array
    {
        $keep = ['leads', 'valid', 'engaged', 'qualified', 'interested', 'visits', 'reservations', 'appointments', 'won', 'spend', 'revenue', 'cpl', 'cpql', 'cac', 'roas', 'qualified_rate', 'won_rate', 'mixed_currencies'];
        $out = array_intersect_key($t, array_flip($keep));
        $out['cost_per_stage'] = self::costPerStage($out);

        return $out;
    }

    /** What reaching each stage cost on average: null with no spend or nobody there, never a division by zero. @param array<string,mixed> $t @return array<string,float|null> */
    private static function costPerStage(array $t): array
    {
        $spend = $t['spend'] ?? null;

        return collect(self::STAGES)->mapWithKeys(fn (string $k) => [$k => $spend !== null && $spend > 0 && ($t[$k] ?? 0) > 0 ? round($spend / $t[$k], 2) : null])->all();
    }

    /**
     * The period's own totals, worked out from the sums, never averaged from the rows. A cost needs a spend that somebody
     * entered or an account reported; without one it is null.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array<string,mixed>
     */
    private static function totals(array $rows): array
    {
        $sum = fn (string $k) => (int) array_sum(array_column($rows, $k));
        $spends = array_filter(array_column($rows, 'spend'), fn ($v) => $v !== null);
        $spend = $spends === [] ? null : round((float) array_sum($spends), 2);
        $leads = $sum('leads');
        $qualified = $sum('qualified');
        $won = $sum('won');
        $revenue = round((float) array_sum(array_column($rows, 'revenue')), 2);

        $t = [
            'leads' => $leads, 'valid' => $sum('valid'), 'contactable' => $sum('contactable'), 'engaged' => $sum('engaged'),
            'qualified' => $qualified, 'interested' => $sum('interested'), 'visits' => $sum('visits'), 'reservations' => $sum('reservations'),
            'appointments' => $sum('appointments'), 'won' => $won,
            'spend' => $spend, 'revenue' => $revenue,
            'cpl' => $spend !== null && $leads > 0 ? round($spend / $leads, 2) : null,
            'cpql' => $spend !== null && $qualified > 0 ? round($spend / $qualified, 2) : null,
            'cac' => $spend !== null && $won > 0 ? round($spend / $won, 2) : null,
            'roas' => $spend !== null && $spend > 0 && ($won === 0 || $revenue > 0) ? round($revenue / $spend, 2) : null,
            'qualified_rate' => LeadCounters::rate($qualified, $leads),
            'won_rate' => LeadCounters::rate($won, $leads),
            'revenue_per_lead' => $leads > 0 ? round($revenue / $leads, 2) : null,
        ];
        $t['cost_per_stage'] = self::costPerStage($t);

        return $t;
    }

    /**
     * Takes money out where the person may not see it, then narrows to the figures the owner kept. Applied to rows,
     * totals and the earlier period alike, so hiding is in the data and not on the page.
     *
     * @param  array<string,mixed>  $payload
     * @param  list<string>|null  $metrics
     * @return array<string,mixed>
     */
    private static function strip(array $payload, bool $money, bool $earnings, ?array $metrics): array
    {
        $drop = array_merge($money ? [] : self::COST_KEYS, $earnings ? [] : self::REVENUE_KEYS, $money && $earnings ? [] : ['roas']);
        $clean = function (?array $row) use ($drop, $metrics) {
            if ($row === null) {
                return null;
            }
            $row = array_diff_key($row, array_flip($drop));
            if ($metrics !== null) {
                $row = array_intersect_key($row, array_flip(array_merge(['key', 'name', 'label', 'platform', 'source', 'cost_per_stage', 'mixed_currencies'], $metrics)));
            }
            // What a stage cost is a spend figure: it leaves with the spend when the owner kept no spend on this component.
            if ($metrics !== null && ! in_array('spend', $metrics, true)) {
                unset($row['cost_per_stage']);
            }

            return $row;
        };

        foreach (['rows', 'totals', 'previous_totals'] as $k) {
            if (! array_key_exists($k, $payload)) {
                continue;
            }
            $payload[$k] = $k === 'rows' ? array_map($clean, $payload[$k]) : $clean($payload[$k]);
        }
        if (isset($payload['sources'])) {
            foreach (['totals', 'previous_totals'] as $k) {
                if (isset($payload['sources'][$k]) && ! $earnings) {
                    unset($payload['sources'][$k]['revenue']);
                }
            }
            if (! $earnings) {
                $payload['sources']['rows'] = array_map(fn (array $r) => array_diff_key($r, ['revenue' => 1]), $payload['sources']['rows']);
            }
        }

        return $payload;
    }
}
