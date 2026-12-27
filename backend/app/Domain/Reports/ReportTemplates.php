<?php

namespace App\Domain\Reports;

use App\Domain\Analytics\DecisionMetrics;
use App\Domain\Sales\SalesIntelligence;
use App\Enums\Platform;
use App\Models\Partner;
use App\Models\ReportShare;

/**
 * What a shared report can show, the starting points, and how a report is laid out.
 *
 * A report is an ordered list of sections. Each line says whether the section is on, who sees it
 * (`public`: anyone with the link; `team`: only the people in the workspace, in the preview) and
 * the period it covers (its own, or the report's). Money is its own set of sections, apart from the
 * volumes: a client or a broker is usually shown how many people came, saw and bought, and not what
 * the ads cost or what the company earned. A section that is off is not hidden by the page — it is
 * not in the response at all.
 */
class ReportTemplates
{
    /** Every section, in the order a report lists them when nobody has said otherwise. @var list<string> */
    public const SECTIONS = [
        'kpi_volume', 'kpi_cost', 'kpi_revenue', 'funnel', 'interested', 'qualification', 'visits', 'reservations', 'trend',
        'platforms', 'campaigns', 'attribution', 'team', 'sources', 'automation', 'tracking_health', 'insights', 'recommendations', 'statement',
        // The four pages of the management report: marketing, sales, automation and tracking, each a group of figures.
        'exec_marketing', 'exec_sales', 'exec_automation', 'exec_tracking',
        // The period-against-period board: every figure the report may show, with its raw value a period earlier.
        'comparison',
        // Sales intelligence: the headline figures, the same figures cut three ways, why leads were lost, and what automation did.
        'sales_intel', 'sales_breakdown', 'loss_reasons', 'automation_share',
        // What the spend became: lead quality along the whole chain, and marketing against sales by platform, project or company.
        'quality', 'marketing_sales',
        // The real-estate sales template: source to reservation, project and unit type, stage durations, stalls, losses, value.
        'real_estate',
        // The decision metrics: contact coverage, qualification, attribution coverage, cost per outcome and return, from `DecisionMetrics`.
        'decision_metrics',
        // The ads and the site: which creatives and which tracking links brought the people.
        'content', 'site', 'sales_funnel',
        // Ad level, form level and the ads against the period before: counts, and cost only where cost is on.
        'ads', 'forms', 'ad_comparison',
        // Any lead dimension cut by its values (a column or one of the workspace's own choice fields), with the period before.
        'breakdown',
    ];

    /**
     * The one map between a report component's figure and the KpiRegistry key that defines it, for the figures that are a lead count the
     * registry already names. A figure here is the same number as the registry's and as the list the registry opens; a link may carry
     * it only when the registry marks it `external_safe`.
     *
     * @var array<string,string>
     */
    public const KPI_OF = [
        'contacted' => 'contacted', 'qualified' => 'qualified', 'interested' => 'interested', 'visits' => 'visit', 'reservations' => 'reservation',
        'won' => 'won', 'attempted' => 'attempted', 'reached' => 'reached',
    ];

    /**
     * Figures with no registry key, each defined by its own report section (a rate, a duration, a breakdown, a count of events). They are
     * listed so that a new figure cannot appear in a component without somebody deciding which of the two it is.
     *
     * @var list<string>
     */
    public const OWN_FIGURES = [
        'leads', 'rate', 'lost', 'response_minutes', 'score', 'opportunities', 'quality', 'qualification_rate', 'conversion_rate', 'cycle_days', 'count', 'share',
        'reasons', 'events', 'tasks', 'takeover_rate', 'estimated_minutes', 'valid', 'contactable', 'engaged', 'appointments', 'qualified_rate', 'funnel', 'rates',
        'sources', 'projects', 'unit_types', 'stage_days', 'stalled', 'losses', 'ctr', 'fatigue', 'previous', 'clicks', 'visitors', 'accepted', 'eligible',
        'attribution_coverage', 'attempt_coverage', 'contact_rate',
    ];

    /**
     * The registry of report components: what each section is (card, chart, table, funnel or a plain
     * section) and which of its figures an owner may switch on or off. A section with no entry here
     * is a plain section with no choice of figures — adding a key to SECTIONS registers it, and the
     * registry test fails until it has a permission in `config/features.php`.
     *
     * `metrics` are the figures a component can carry; `money_metrics` are the ones that are money and
     * leave with the cost or revenue section whatever was chosen.
     */
    public const COMPONENTS = [
        'kpi_volume' => ['type' => 'card', 'metrics' => ['leads', 'interested', 'visits', 'reservations', 'won']],
        'kpi_cost' => ['type' => 'card', 'metrics' => ['spend', 'cpl', 'cac', 'roas'], 'money_metrics' => ['spend', 'cpl', 'cac', 'roas']],
        'kpi_revenue' => ['type' => 'card', 'metrics' => ['revenue'], 'money_metrics' => ['revenue']],
        'funnel' => ['type' => 'funnel', 'metrics' => ['rate', 'lost', 'cost'], 'money_metrics' => ['cost']],
        'trend' => ['type' => 'chart', 'metrics' => ['leads', 'interested', 'visits', 'reservations', 'won', 'spend', 'revenue'], 'money_metrics' => ['spend', 'revenue']],
        'platforms' => ['type' => 'chart', 'metrics' => ['leads', 'qualified', 'interested', 'visits', 'reservations', 'won', 'spend', 'revenue'], 'money_metrics' => ['spend', 'revenue']],
        'campaigns' => ['type' => 'table', 'metrics' => ['leads', 'qualified', 'interested', 'visits', 'reservations', 'won', 'spend', 'cpl', 'cac', 'roas', 'revenue'], 'money_metrics' => ['spend', 'cpl', 'cac', 'roas', 'revenue']],
        'sources' => ['type' => 'table', 'metrics' => ['leads', 'contacted', 'qualified', 'won', 'response_minutes', 'score']],
        'team' => ['type' => 'chart', 'metrics' => ['leads', 'contacted', 'qualified', 'interested', 'visits', 'reservations', 'won', 'response_minutes', 'score']],
        'sales_intel' => ['type' => 'card', 'metrics' => SalesIntelligence::FIGURES, 'money_metrics' => ['cpl', 'cost_per_opportunity', 'revenue', 'avg_deal']],
        'sales_breakdown' => ['type' => 'table', 'metrics' => SalesIntelligence::FIGURES, 'money_metrics' => ['cpl', 'cost_per_opportunity', 'revenue', 'avg_deal']],
        'loss_reasons' => ['type' => 'chart', 'metrics' => ['count', 'share']],
        // The sales funnel as one view: the stages with their rates, and why people were lost, from one cohort.
        'sales_funnel' => ['type' => 'funnel', 'metrics' => ['rate', 'lost', 'cost', 'reasons'], 'money_metrics' => ['cost']],
        'automation_share' => ['type' => 'chart', 'metrics' => ['share', 'events', 'leads', 'tasks', 'takeover_rate', 'estimated_minutes']],
        'quality' => ['type' => 'chart', 'metrics' => ['leads', 'valid', 'contactable', 'engaged', 'qualified', 'appointments', 'won', 'spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue', 'qualified_rate'], 'money_metrics' => ['spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue']],
        'marketing_sales' => ['type' => 'chart', 'metrics' => ['leads', 'qualified', 'won', 'spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue', 'qualified_rate'], 'money_metrics' => ['spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue']],
        'real_estate' => ['type' => 'chart', 'metrics' => ['funnel', 'rates', 'costs', 'sources', 'projects', 'unit_types', 'stage_days', 'stalled', 'losses', 'money', 'confirmed'], 'money_metrics' => ['costs', 'money', 'confirmed']],
        'content' => ['type' => 'chart', 'metrics' => ['leads', 'qualified', 'won', 'ctr', 'fatigue', 'spend', 'cpql'], 'money_metrics' => ['spend', 'cpql']],
        'breakdown' => ['type' => 'chart', 'metrics' => ['count', 'share', 'previous']],
        'ads' => ['type' => 'table', 'metrics' => ['leads', 'qualified', 'won', 'spend', 'cpl'], 'money_metrics' => ['spend', 'cpl']],
        'forms' => ['type' => 'table', 'metrics' => ['leads', 'qualified', 'won']],
        'ad_comparison' => ['type' => 'table', 'metrics' => ['leads', 'qualified', 'won', 'spend', 'cpl'], 'money_metrics' => ['spend', 'cpl']],
        'site' => ['type' => 'chart', 'metrics' => ['clicks', 'visitors', 'leads', 'qualified', 'won']],
        'decision_metrics' => ['type' => 'card', 'metrics' => DecisionMetrics::FIGURES, 'money_metrics' => ['cpl', 'cost_per_qualified', 'cost_per_visit', 'cost_per_sale', 'roas', 'spend', 'revenue']],
        'comparison' => ['type' => 'table', 'metrics' => ['leads', 'interested', 'visits', 'reservations', 'won', 'spend', 'cpl', 'cac', 'roas', 'revenue'], 'money_metrics' => ['spend', 'cpl', 'cac', 'roas', 'revenue']],
    ];

    /** Sections that mean something only in a partner's own report. */
    public const PARTNER_ONLY = ['statement'];

    /** The money in the report: sections that may not be offered to somebody who should not see them. */
    public const MONEY = ['kpi_cost', 'kpi_revenue', 'exec_marketing', 'exec_sales'];

    public const VISIBILITY = ['public', 'team'];

    public const PERIODS = [7, 30, 90, 365];

    /** Sections built from engines that cannot be narrowed to a platform: left out rather than shown unfiltered. */
    public const NOT_BY_PLATFORM = ['site', 'attribution', 'automation', 'tracking_health', 'insights', 'recommendations', 'statement', 'exec_marketing', 'exec_sales', 'exec_automation', 'exec_tracking'];

    /** Each template: the sections it starts with, in the order they appear. */
    public const TEMPLATES = [
        'executive' => ['kpi_volume', 'kpi_cost', 'kpi_revenue', 'funnel', 'trend', 'platforms'],
        'marketing' => ['kpi_volume', 'kpi_cost', 'funnel', 'trend', 'platforms', 'campaigns', 'attribution'],
        'sales' => ['kpi_volume', 'funnel', 'interested', 'visits', 'reservations', 'trend', 'team'],
        'client' => ['kpi_volume', 'funnel', 'trend'],
        // For an investor: what came in, how far it got, what it returned, and what to do about it.
        'investor' => ['kpi_volume', 'kpi_revenue', 'funnel', 'reservations', 'trend', 'insights', 'recommendations'],
        // For a partner: their own leads down the funnel, and nothing about the company's money or other people.
        'partner' => ['kpi_volume', 'funnel', 'trend'],
        // A partner's statement: what they brought, what they are owed and have been paid.
        'statement' => ['kpi_volume', 'statement', 'funnel', 'trend'],
        // The management report: marketing, sales, automation and tracking in one place, then the funnel, the trend and what to do.
        'executive_management' => ['exec_marketing', 'exec_sales', 'funnel', 'exec_automation', 'exec_tracking', 'trend', 'insights', 'recommendations'],
        // The owner's real-estate report: arrivals, the visit-to-sale funnel, the hold on units, then the real-estate board (confirmed cost and revenue inside it).
        'real_estate' => ['kpi_volume', 'kpi_revenue', 'funnel', 'real_estate', 'reservations', 'trend'],
        'management' => self::SECTIONS,
    ];

    /** What a partner's report may never carry, whatever was switched on: the company's own cost and other people's data. */
    public const NOT_FOR_PARTNERS = ['breakdown', 'ads', 'forms', 'ad_comparison', 'content', 'site', 'sales_funnel', 'kpi_cost', 'platforms', 'campaigns', 'attribution', 'team', 'sources', 'automation', 'tracking_health', 'insights', 'recommendations', 'exec_marketing', 'exec_sales', 'exec_automation', 'exec_tracking', 'sales_intel', 'sales_breakdown', 'loss_reasons', 'automation_share', 'quality', 'marketing_sales', 'decision_metrics', 'real_estate'];

    /**
     * Every section's descriptor: what it is and which figures it can carry. Built from SECTIONS so a
     * section can never be missing from it.
     *
     * @return array<string,array{key:string,type:string,money:bool,metrics:list<string>,money_metrics:list<string>,by_platform:bool}>
     */
    public static function components(): array
    {
        return collect(self::SECTIONS)->mapWithKeys(fn (string $key) => [$key => [
            'key' => $key,
            'type' => self::COMPONENTS[$key]['type'] ?? 'section',
            'money' => in_array($key, self::MONEY, true),
            'metrics' => self::COMPONENTS[$key]['metrics'] ?? [],
            'money_metrics' => self::COMPONENTS[$key]['money_metrics'] ?? [],
            'by_platform' => ! in_array($key, self::NOT_BY_PLATFORM, true),
        ]])->all();
    }

    /**
     * The figures a component was told to carry, cleaned against the registry: only ones it can carry, in the
     * registry's order. `null` means "all of them" — nothing chosen, or everything chosen, or nothing valid.
     *
     * @param  mixed  $given
     * @return list<string>|null
     */
    public static function cleanMetrics(string $section, $given): ?array
    {
        $known = self::COMPONENTS[$section]['metrics'] ?? [];

        if ($known === [] || ! is_array($given)) {
            return null;
        }

        $chosen = array_values(array_filter($known, fn (string $m) => in_array($m, $given, true)));

        return $chosen === [] || count($chosen) === count($known) ? null : $chosen;
    }

    /**
     * The platforms a component was narrowed to: only real platforms, and none for a section that cannot be narrowed.
     * `null` means "whatever the report itself shows".
     *
     * @param  mixed  $given
     * @return list<string>|null
     */
    public static function cleanPlatforms(string $section, $given): ?array
    {
        if (! is_array($given) || in_array($section, self::NOT_BY_PLATFORM, true)) {
            return null;
        }

        $chosen = array_values(array_unique(array_filter($given, fn ($p) => is_string($p) && Platform::tryFrom($p) !== null)));

        return $chosen === [] ? null : $chosen;
    }

    /** @return list<string> the template's sections in order, then the rest (off) */
    private static function order(string $template): array
    {
        $on = self::TEMPLATES[$template] ?? self::TEMPLATES['executive'];

        return array_merge($on, array_values(array_diff(self::SECTIONS, $on)));
    }

    /** @return array<string,bool> every section, on or off, for a template */
    public static function sectionsFor(string $template): array
    {
        $on = self::TEMPLATES[$template] ?? self::TEMPLATES['executive'];

        return collect(self::SECTIONS)->mapWithKeys(fn (string $section) => [$section => in_array($section, $on, true)])->all();
    }

    /** @return list<array{key:string,on:bool,visible_to:string,days:?int}> a template's layout: its own order, the rest off */
    public static function layoutFor(string $template): array
    {
        $on = self::TEMPLATES[$template] ?? self::TEMPLATES['executive'];

        return array_map(fn (string $key) => ['key' => $key, 'on' => in_array($key, $on, true), 'visible_to' => 'public', 'days' => null], self::order($template));
    }

    /**
     * What a partner's report really has: it loses the company's cost and everything about other
     * campaigns, platforms and people, and loses revenue unless the partner is allowed it.
     *
     * @param  array<string,bool>  $sections
     * @return array<string,bool>
     */
    public static function effective(array $sections, ?Partner $partner): array
    {
        if ($partner === null) {
            return $sections;
        }

        foreach (self::NOT_FOR_PARTNERS as $hidden) {
            $sections[$hidden] = false;
        }

        $sections['kpi_revenue'] = ($sections['kpi_revenue'] ?? false) && $partner->show_revenue;

        return $sections;
    }

    /** Only known sections, each a boolean; anything missing is off. @param  array<string,mixed>  $given */
    public static function normalise(array $given): array
    {
        return collect(self::SECTIONS)->mapWithKeys(fn (string $section) => [$section => (bool) ($given[$section] ?? false)])->all();
    }

    /**
     * Cleans a layout somebody sent: known sections only, each once, in the order given, with every
     * section that was left out added at the end (off). Anything unreadable becomes the default.
     *
     * @param  list<array<string,mixed>>  $given
     * @return list<array<string,mixed>>
     */
    public static function normaliseLayout(array $given, string $template): array
    {
        $seen = [];
        $out = [];

        foreach ($given as $row) {
            $key = $row['key'] ?? null;

            if (! in_array($key, self::SECTIONS, true) || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $days = $row['days'] ?? null;
            $metrics = self::cleanMetrics($key, $row['options']['metrics'] ?? null);
            $platforms = self::cleanPlatforms($key, $row['options']['platforms'] ?? null);
            $options = ($metrics !== null ? ['metrics' => $metrics] : []) + ($platforms !== null ? ['platforms' => $platforms] : []);
            $out[] = [
                'key' => $key,
                'on' => (bool) ($row['on'] ?? false),
                'visible_to' => in_array($row['visible_to'] ?? 'public', self::VISIBILITY, true) ? $row['visible_to'] ?? 'public' : 'public',
                'days' => in_array($days, self::PERIODS, true) ? (int) $days : null,
            ] + ($options !== [] ? ['options' => $options] : []);
        }

        foreach (self::order($template) as $key) {
            if (! isset($seen[$key])) {
                $out[] = ['key' => $key, 'on' => false, 'visible_to' => 'public', 'days' => null];
            }
        }

        return $out;
    }

    /**
     * A share's layout: the one saved, or — for a share made with a plain on/off map — the template's
     * order with that map's switches applied.
     *
     * @return list<array{key:string,on:bool,visible_to:string,days:?int}>
     */
    public static function layoutOf(ReportShare $share): array
    {
        if (! empty($share->layout)) {
            return self::normaliseLayout($share->layout, $share->template);
        }

        $map = $share->sections ?? [];

        return array_map(fn (array $row) => ['on' => (bool) ($map[$row['key']] ?? false)] + $row, self::layoutFor($share->template));
    }

    /**
     * The sections a viewer is given, in order: on, permitted for a partner, and visible to the
     * audience. `team` sees everything that is on; `public` does not see what is for the team only.
     *
     * @return list<array{key:string,days:?int,metrics:?list<string>,platforms:?list<string>}>
     */
    public static function plan(ReportShare $share, string $audience = 'public'): array
    {
        $partner = $share->partner_id ? $share->partner : null;
        $allowed = self::effective(array_column(array_map(fn ($r) => ['k' => $r['key'], 'v' => $r['on']], self::layoutOf($share)), 'v', 'k'), $partner);

        return collect(self::layoutOf($share))
            ->filter(fn (array $row) => ($allowed[$row['key']] ?? false) && ($audience === 'team' || $row['visible_to'] === 'public') && ($partner !== null || ! in_array($row['key'], self::PARTNER_ONLY, true)))
            ->map(fn (array $row) => ['key' => $row['key'], 'days' => $row['days'], 'metrics' => $row['options']['metrics'] ?? null, 'platforms' => $row['options']['platforms'] ?? null])
            ->values()->all();
    }
}
