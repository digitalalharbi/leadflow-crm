<?php

namespace App\Domain\Analytics;

use App\Domain\Leads\LeadCounters;
use App\Domain\Tracking\LeadOrigins;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The decision metrics, defined once.
 *
 * Every rate and cost on the command centre, the marketing board, the sales board, the team board and in a live,
 * saved or shared report is computed here, from the same SQL conditions as `LeadFunnel::stages()` and
 * `LeadCounters`, so one number cannot mean two things on two screens.
 *
 * THREE KINDS OF NUMBER, never mixed in one figure
 *
 *   inventory   what is on the desk right now (`LeadCounters` rules over every open lead, whenever it arrived).
 *   cohort      the leads ACCEPTED in the period, and what became of each of them since. Every rate and cost below.
 *   activity    what people did in the period, whenever the lead arrived (attempts made, wins closed).
 *
 * THE COHORT
 *
 *   accepted    lead rows created in the period.
 *   eligible    accepted, minus imported history (a spreadsheet row "arrives" today and was worked months ago). Every
 *               denominator is `eligible`. A person is one lead per workspace (phone-key duplicate detection), so
 *               accepted leads are unique people for now; a later split into contact and opportunity changes this
 *               class and nothing else.
 *   attempted   eligible, and somebody has tried: a first-contact stamp, a reply, or a stage past "new"
 *               (the funnel's own `contacted`). An automatic message is not a person's attempt only where the
 *               stamp is not set by it; this is the funnel's definition and the limit is stated, not hidden.
 *   reached     eligible, and the customer answered or the lead was moved to a reply-based stage or beyond
 *               (the funnel's `replied` step).
 *   qualified   eligible, and reached "qualified" or anything after it (`LeadFunnel::stages()['qualified']`).
 *   visits      eligible, and a visit was completed or the lead went past it.
 *   won         eligible, status won.
 *   attributed  eligible, and the origin has evidence: a tracking link, a named campaign/ad set/ad, or an organic
 *               signal (`LeadOrigins`). `paid_missing` and `untraceable` are the unattributed ones, with their reason.
 *
 * THE MODEL (stated on every response): `evidence` — a lead is credited to what its own record proves (first touch
 * link, then provider campaign data, then UTM). Nothing is credited because an ad ran in the same project.
 * Revenue is the deal value of won leads whose origin is a tracking link or a named campaign, never an expected
 * value. Spend is the ad accounts' (and manual) spend for the same period and project; spend of this week is not
 * divided by a cohort closed in an earlier month without saying so (`cohort` is stated beside every cost).
 *
 * ABSENT IS NOT ZERO. A rate with no denominator, a cost with no spend (or spend in several currencies), a ROAS whose
 * won deals carry no value: value `null` and a `reason`. A real zero (0 attempted of 40) is `0.0`.
 */
final class DecisionMetrics
{
    /** Below this many eligible leads a row is shown but never ranked: a rate over 6 leads is not a comparison. */
    public const MIN_SAMPLE = 20;

    public const MODEL = 'evidence';

    /** Origins whose source is proved by the lead's own record. */
    public const KNOWN = ['tracked', 'campaign', 'organic'];

    /** Origins that credit revenue to an ad or a link. */
    public const CREDITED = ['tracked', 'campaign'];

    public const LEVELS = ['platform', 'campaign', 'ad', 'link', 'form'];

    /** Rates: key => [numerator count, denominator count]. */
    public const RATES = [
        'attempt_coverage' => ['attempted', 'eligible'],
        'contact_rate' => ['reached', 'eligible'],
        'qualification_rate' => ['qualified', 'eligible'],
        'visit_rate' => ['visits', 'eligible'],
        'win_rate' => ['won', 'eligible'],
        'attribution_coverage' => ['attributed', 'eligible'],
    ];

    /** Costs: key => the count the spend is divided by. */
    public const COSTS = ['cpl' => 'eligible', 'cost_per_qualified' => 'qualified', 'cost_per_visit' => 'visits', 'cost_per_sale' => 'won'];

    /** Figures that are money: they leave with the cost or revenue permission, in the response itself. */
    public const COST_KEYS = ['cpl', 'cost_per_qualified', 'cost_per_visit', 'cost_per_sale', 'spend', 'roas'];

    public const REVENUE_KEYS = ['revenue', 'roas'];

    /** Every figure a decision component can carry. */
    public const FIGURES = ['accepted', 'eligible', 'attempted', 'reached', 'qualified', 'visits', 'won', 'attribution_coverage', 'attempt_coverage', 'contact_rate', 'qualification_rate', 'cpl', 'cost_per_qualified', 'cost_per_visit', 'cost_per_sale', 'roas', 'spend', 'revenue'];

    /**
     * What each metric is, for the tooltip that replaces a paragraph: kind, numerator, denominator and whether it is money.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function definitions(): array
    {
        $out = [];

        foreach (self::RATES as $key => [$num, $den]) {
            $out[$key] = ['kind' => 'rate', 'cohort' => 'accepted', 'numerator' => $num, 'denominator' => $den, 'unit' => 'percent', 'money' => false];
        }
        foreach (self::COSTS as $key => $den) {
            $out[$key] = ['kind' => 'cost', 'cohort' => 'accepted', 'numerator' => 'spend', 'denominator' => $den, 'unit' => 'currency', 'money' => true];
        }
        $out['roas'] = ['kind' => 'ratio', 'cohort' => 'accepted', 'numerator' => 'revenue', 'denominator' => 'spend', 'unit' => 'times', 'money' => true];

        return $out;
    }

    /** The SQL of every count, over a query on `leads`. @return array<string,string> alias => aggregate */
    public static function countSql(): array
    {
        $s = LeadFunnel::stages();
        $live = LeadCounters::liveSql();
        $origin = '('.LeadOrigins::caseSql().')';
        $known = self::in(self::KNOWN);
        $credited = self::in(self::CREDITED);
        // A person's attempt and reach, when the contact-attempt clocks exist (`LeadCounters` owns that rule: only a
        // person attempts, a reach implies an attempt). Until they do, the funnel's own `contacted` / `replied` steps.
        $contacted = in_array('attempted', LeadCounters::KEYS, true) ? LeadCounters::rule('attempted') : "(leads.first_contact_at is not null or leads.first_response_at is not null or leads.status <> 'new')";
        $reached = in_array('reached', LeadCounters::KEYS, true) ? LeadCounters::rule('reached') : "(leads.first_response_at is not null or leads.status in ('replied','qualified','appointment','negotiation','won'))";

        return [
            'accepted' => 'count(*)',
            'eligible' => "count(*) filter (where {$live})",
            'attempted' => "count(*) filter (where {$live} and {$contacted})",
            'reached' => "count(*) filter (where {$live} and {$reached})",
            'qualified' => "count(*) filter (where {$live} and {$s['qualified']})",
            'visits' => "count(*) filter (where {$live} and {$s['visit']})",
            'won' => "count(*) filter (where {$live} and {$s['won']})",
            'attributed' => "count(*) filter (where {$live} and {$origin} in ({$known}))",
            'won_credited' => "count(*) filter (where {$live} and {$s['won']} and {$origin} in ({$credited}))",
            'won_valued' => "count(*) filter (where {$live} and {$s['won']} and {$origin} in ({$credited}) and leads.deal_value_minor is not null)",
            'revenue_minor' => "coalesce(sum(leads.deal_value_minor) filter (where {$live} and {$s['won']} and {$origin} in ({$credited})), 0)",
        ];
    }

    /** @param list<string> $values */
    private static function in(array $values): string
    {
        return implode(',', array_map(fn (string $v) => "'{$v}'", $values));
    }

    /** @return string the select list of every count */
    public static function select(): string
    {
        return collect(self::countSql())->map(fn (string $sql, string $alias) => "{$sql} as {$alias}")->implode(', ');
    }

    /**
     * The counts of a cohort, in one pass.
     *
     * @param  Builder<Lead>  $cohort  already scoped: tenant, visibility, period, project, source
     * @return array<string,int>
     */
    public static function counts(Builder $cohort): array
    {
        $row = (clone $cohort)->reorder()->selectRaw(self::select())->first();

        return self::cast($row);
    }

    /** @return array<string,int> */
    private static function cast(object $row): array
    {
        return collect(array_keys(self::countSql()))->mapWithKeys(fn (string $k) => [$k => (int) $row->{$k}])->all();
    }

    /**
     * One metric: the value, what it is made of and, when it cannot be known, why.
     *
     * @return array{value:float|null,numerator:int|float,denominator:int|float,reason:string|null}
     */
    private static function figure(?float $value, int|float $num, int|float $den, ?string $reason = null): array
    {
        return ['value' => $value, 'numerator' => $num, 'denominator' => $den, 'reason' => $value === null ? $reason : null];
    }

    /**
     * Every rate, cost and the return, from a cohort's counts.
     *
     * @param  array<string,int>  $c  `counts()`
     * @param  float|null  $spend  matched spend for the period; null when nobody recorded any
     * @param  bool  $mixed  the spend is in more than one currency
     * @return array<string,array{value:float|null,numerator:int|float,denominator:int|float,reason:string|null}>
     */
    public static function metrics(array $c, ?float $spend, bool $mixed = false): array
    {
        $out = [];

        foreach (self::RATES as $key => [$num, $den]) {
            $out[$key] = self::figure(LeadCounters::rate($c[$num], $c[$den]), $c[$num], $c[$den], 'no_denominator');
        }

        $spendReason = $mixed ? 'mixed_currency' : ($spend === null || $spend <= 0 ? 'no_spend' : null);

        foreach (self::COSTS as $key => $den) {
            $out[$key] = $spendReason !== null
                ? self::figure(null, 0, $c[$den], $spendReason)
                : self::figure($c[$den] > 0 ? round($spend / $c[$den], 2) : null, $spend, $c[$den], 'no_denominator');
        }

        // Return: only on revenue that is confirmed and credited, over spend the same period matched. Won deals that
        // carry no value make it unknown rather than zero; no credited win at all is a real zero.
        $revenue = round($c['revenue_minor'] / 100, 2);
        $roasReason = $spendReason ?? ($c['won_credited'] > 0 && $c['won_valued'] === 0 ? 'revenue_not_recorded' : null);
        $out['roas'] = $roasReason !== null
            ? self::figure(null, $revenue, (float) $spend, $roasReason)
            : self::figure(round($revenue / $spend, 2), $revenue, $spend);

        return $out;
    }

    /**
     * A cohort as one payload: its counts, its figures, and the terms they were computed under.
     *
     * @param  Builder<Lead>  $cohort
     * @param  array{from:string,to:string,timezone:string,currency:string}  $terms
     * @return array<string,mixed>
     */
    public static function summary(Builder $cohort, ?float $spend, bool $mixed, bool $costs, bool $earnings, array $terms): array
    {
        $counts = self::counts($cohort);

        return self::shape($counts, $spend, $mixed, $costs, $earnings) + ['meta' => $terms + ['cohort' => 'accepted', 'model' => self::MODEL, 'definitions' => array_keys(self::definitions())]];
    }

    /**
     * Counts and figures with the money a viewer may not see removed from the result itself (not hidden by the page).
     *
     * @param  array<string,int>  $counts
     * @return array<string,mixed>
     */
    public static function shape(array $counts, ?float $spend, bool $mixed, bool $costs, bool $earnings): array
    {
        $metrics = self::metrics($counts, $spend, $mixed);
        $unattributed = max(0, $counts['eligible'] - $counts['attributed']);

        $metrics = array_filter($metrics, fn (string $key) => ($costs || ! in_array($key, self::COST_KEYS, true)) && ($earnings || ! in_array($key, self::REVENUE_KEYS, true)), ARRAY_FILTER_USE_KEY);

        return [
            'counts' => array_diff_key($counts, ['revenue_minor' => 1, 'won_credited' => 1, 'won_valued' => 1]) + ['unattempted' => max(0, $counts['eligible'] - $counts['attempted']), 'unattributed' => $unattributed],
            'metrics' => $metrics,
        ]
            + ($costs ? ['spend' => $spend, 'mixed_currency' => $mixed] : [])
            + ($earnings ? ['revenue' => round($counts['revenue_minor'] / 100, 2)] : []);
    }

    /**
     * Why the unattributed ones are unattributed, by origin class: the answer to "where is my attribution gap".
     *
     * @param  Builder<Lead>  $cohort
     * @return array<string,int>
     */
    public static function origins(Builder $cohort): array
    {
        $live = LeadCounters::liveSql();
        $rows = (clone $cohort)->reorder()->whereRaw($live)->selectRaw('('.LeadOrigins::caseSql().') as origin, count(*) as n')->groupByRaw('1')->pluck('n', 'origin');

        return collect(LeadOrigins::CLASSES)->mapWithKeys(fn (string $c) => [$c => (int) ($rows[$c] ?? 0)])->all();
    }

    /**
     * The cohort cut by one level. Every lead falls in exactly one row (those with no value fall in the unattributed
     * row), so the rows add up to the total and a drill-down cannot count a lead twice. Past `$limit` rows the rest
     * are one row, still added in.
     *
     * @param  Builder<Lead>  $cohort
     * @param  array<string,float|null>  $spendBy  key => spend for the levels that have spend (platform, campaign)
     * @return array{level:string,rows:list<array<string,mixed>>}
     */
    public static function breakdown(Builder $cohort, string $level, array $spendBy = [], bool $mixed = false, bool $costs = true, bool $earnings = true, int $limit = 30): array
    {
        $level = in_array($level, self::LEVELS, true) ? $level : 'platform';

        [$keySql, $nameSql] = match ($level) {
            'platform' => ["coalesce(leads.platform::text,'')", "coalesce(leads.platform::text,'')"],
            'campaign' => ["coalesce(leads.platform::text,'') || '|' || coalesce(nullif(leads.campaign_name,''), nullif(leads.campaign_id,''), '')", "coalesce(nullif(leads.campaign_name,''), nullif(leads.campaign_id,''), '')"],
            'ad' => ["coalesce(nullif(leads.ad_id,''),'')", "coalesce(nullif(leads.ad_id,''),'')"],
            'link' => ["coalesce(leads.first_touch_link_id::text,'')", "coalesce(leads.first_touch_link_id::text,'')"],
            'form' => ["coalesce(nullif(leads.form_id,''),'')", "coalesce(nullif(leads.form_id,''),'')"],
        };

        $rows = (clone $cohort)->reorder()->selectRaw("{$keySql} as gkey, {$nameSql} as gname, ".self::select())
            ->groupByRaw('1, 2')->orderByRaw('count(*) filter (where '.LeadCounters::liveSql().') desc')->orderByRaw('1')->limit(500)->get();

        $names = $level === 'link' ? self::linkNames($rows->pluck('gkey')->filter()->map(fn ($k) => (int) $k)->all()) : [];

        $built = $rows->map(function ($row) use ($level, $spendBy, $mixed, $costs, $earnings, $names) {
            $counts = self::cast($row);
            $key = (string) $row->gkey;
            $blank = $key === '' || $key === '|';
            $spend = $level === 'platform' || $level === 'campaign' ? ($spendBy[$key] ?? null) : null;

            return [
                'key' => $blank ? null : $key,
                'name' => $blank ? null : ($names[$key] ?? (string) $row->gname),
                'unattributed' => $blank,
                'sample' => $counts['eligible'],
                'low_sample' => $counts['eligible'] < self::MIN_SAMPLE,
            ] + self::shape($counts, $spend, $mixed, $costs, $earnings);
        })->values()->all();

        if (count($built) > $limit) {
            $rest = array_slice($built, $limit);
            $built = array_slice($built, 0, $limit);
            $sum = fn (string $k) => array_sum(array_map(fn ($r) => $r['counts'][$k] ?? 0, $rest));
            $counts = collect(array_keys(self::countSql()))->mapWithKeys(fn (string $k) => [$k => $k === 'revenue_minor' ? (int) round(array_sum(array_map(fn ($r) => ($r['revenue'] ?? 0) * 100, $rest))) : $sum($k)])->all();
            $built[] = ['key' => null, 'name' => null, 'unattributed' => false, 'rest' => count($rest), 'sample' => $counts['eligible'], 'low_sample' => false]
                + self::shape($counts + ['won_credited' => 0, 'won_valued' => 0], null, $mixed, $costs, $earnings);
        }

        return ['level' => $level, 'rows' => $built];
    }

    /** @param list<int> $ids @return array<string,string> */
    private static function linkNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('tracking_links')->whereIn('id', $ids)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all();
    }
}
