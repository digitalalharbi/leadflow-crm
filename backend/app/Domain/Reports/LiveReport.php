<?php

namespace App\Domain\Reports;

use App\Domain\Analytics\DecisionMetrics;
use App\Domain\Analytics\KpiRegistry;
use App\Domain\Analytics\LeadBreakdown;
use App\Domain\Analytics\LeadFunnel;
use App\Domain\Campaigns\CampaignRevenue;
use App\Domain\Campaigns\CreativePerformance;
use App\Domain\Conversions\ConversionHealth;
use App\Domain\Insights\Recommendations;
use App\Domain\Leads\InterestSlaStats;
use App\Domain\Leads\LeadCounters;
use App\Domain\Partners\CommissionLedger;
use App\Domain\RealEstate\RealEstateReport;
use App\Domain\Sales\RepPerformance;
use App\Domain\Sales\SalesFilters;
use App\Domain\Sales\SalesIntelligence;
use App\Domain\Tracking\AttributionReport;
use App\Domain\Tracking\LinkStats;
use App\Domain\Tracking\TrackingHealth;
use App\Enums\QualificationStatus;
use App\Models\Ad;
use App\Models\Appointment;
use App\Models\AutomationActionLog;
use App\Models\CampaignSpend;
use App\Models\ConversionExport;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MetricSnapshot;
use App\Models\ReportShare;
use App\Models\Reservation;
use App\Models\TrackingLink;
use App\Models\User;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind a shared link, computed when it is opened.
 *
 * Built from the same engine as the campaign-revenue screen, so a shared figure is the one the
 * team sees. Only the sections that are on are computed, in the order the owner chose, each over
 * its own period if it has one; and only what a section is allowed to show is returned: costs leave
 * with `kpi_cost`, revenue with `kpi_revenue`, everywhere they would otherwise appear (the funnel's
 * cost per step, the trend's spend, the platform mix, the campaign table, a recommendation that
 * quotes what a campaign spent).
 *
 * `audience` is who is asking: `public` is somebody with the link, `team` is the workspace looking
 * at its own report (the preview), which also sees the sections kept for the team.
 */
class LiveReport
{
    /** @var array<string,array<string,mixed>> CampaignRevenue builds by window, for this report */
    private array $engine = [];

    /** @return array<string,mixed> */
    /**
     * @param  (callable(string):bool)|null  $allowed  for a signed-in viewer: which sections they may see at all — what
     *                                                 they may not is not built, let alone shown
     */
    public function build(ReportShare $share, string $audience = 'public', ?callable $allowed = null): array
    {
        $this->engine = [];
        $plan = array_values(array_filter(ReportTemplates::plan($share, $audience), fn (array $row) => $allowed === null || $allowed($row['key'])));
        if ($this->platformsOf($share) !== []) {
            $plan = array_values(array_filter($plan, fn (array $row) => ! in_array($row['key'], ReportTemplates::NOT_BY_PLATFORM, true)));
        }

        $keys = array_column($plan, 'key');
        $days = array_column($plan, 'days', 'key');
        // The figures an owner chose for a component; absent means all of them. Only ever narrows what the money gates allow.
        $chosen = array_column($plan, 'metrics', 'key');
        // The sources an owner chose for one component; it only ever narrows what the whole report already shows.
        $sources = array_column($plan, 'platforms', 'key');
        $has = fn (string $section) => in_array($section, $keys, true);
        $money = $has('kpi_cost');
        $earnings = $has('kpi_revenue');
        $currency = $share->tenant?->settings?->currency ?? 'SAR';

        $main = $this->window($share, null);

        $out = [
            'report' => [
                'name' => $share->name,
                'template' => $share->template,
                'days' => $share->days,
                'from' => $main['from']->toDateString(),
                'to' => $main['to']->toDateString(),
                'generated_at' => now()->toIso8601String(),
                'currency' => $currency,
                'compare' => (bool) $share->compare,
                'refresh_seconds' => (int) ($share->refresh_seconds ?: 60),
                'default_view' => $share->default_view === 'slides' ? 'slides' : 'page',
            ] + ($this->platformsOf($share) !== [] ? ['platforms' => $this->platformsOf($share)] : [])
                + (isset($share->filters['from']) ? ['fixed' => true] : [])
                + ($share->compare || $has('comparison') ? ['previous' => ['from' => $main['prev_from']->toDateString(), 'to' => $main['prev_to']->toDateString()]] : []),
            'sections' => $keys,
        ];

        $whole = $share;

        foreach ($keys as $section) {
            $share = $this->scoped($whole, $sources[$section] ?? null);
            $window = $this->window($share, $days[$section] ?? null);

            $out = match ($section) {
                'kpi_volume', 'kpi_cost', 'kpi_revenue' => $this->kpis($out, $share, $section, $window, $chosen[$section] ?? null),
                'funnel' => $out + ['funnel' => $this->narrow($this->funnel($share, $window, $money, $audience), $chosen[$section] ?? null, ['key', 'count', 'definition', 'href', 'previous'])],
                'interested' => $out + ['interested' => InterestSlaStats::for($this->leads($share, $window))],
                'qualification' => $out + ['qualification' => $this->qualification($share, $window)],
                'visits' => $out + ['visits' => $this->visits($share, $window)],
                'reservations' => $out + ['reservations' => $this->reservations($share, $window)],
                'trend' => $this->narrowTrend($this->trend($out, $share, $window, $money, $earnings), $chosen[$section] ?? null),
                'platforms' => $out + ['platforms' => $this->withPrevious($share, $this->narrow($this->platforms($share, $window, $money, $earnings), $chosen[$section] ?? null, ['key']), fn (array $w) => $this->platforms($share, $w, $money, $earnings), $window, ['key'])],
                'campaigns' => $out + ['campaigns' => $this->withPrevious($share, $this->narrow($this->campaigns($share, $window, $money, $earnings), $chosen[$section] ?? null, ['__ref', 'name', 'platform']), fn (array $w) => $this->campaigns($share, $w, $money, $earnings, 200), $window, ['__ref'])],
                'attribution' => $out + ['attribution' => $this->attribution($share, $window, $earnings)],
                'team' => $out + ['team' => $this->withPrevious($share, $this->narrow($this->team($share, $window), $chosen[$section] ?? null, ['__ref', 'name']), fn (array $w) => $this->team($share, $w), $window, ['__ref'])],
                'sources' => $out + ['sources' => $this->withPrevious($share, $this->narrow($this->sources($share, $window), $chosen[$section] ?? null, ['platform']), fn (array $w) => $this->sources($share, $w), $window, ['platform'])],
                'comparison' => $out + ['comparison' => $this->comparison($share, $window, $money, $earnings, $chosen[$section] ?? null)],
                'automation' => $out + ['automation' => $this->automation($window)],
                'tracking_health' => $out + ['tracking_health' => $this->trackingHealth()],
                'exec_marketing' => $out + ['exec_marketing' => $this->execMarketing($share, $window)],
                'exec_sales' => $out + ['exec_sales' => $this->execSales($share, $window)],
                'exec_automation' => $out + ['exec_automation' => $this->execAutomation($share, $window)],
                'exec_tracking' => $out + ['exec_tracking' => $this->execTracking($share, $window)],
                'sales_intel' => $out + ['sales_intel' => $this->salesIntel($share, $window, $money, $earnings, $chosen[$section] ?? null)],
                'sales_breakdown' => $out + ['sales_breakdown' => $this->salesBreakdown($share, $window, $money, $earnings, $chosen[$section] ?? null)],
                'loss_reasons' => $out + ['loss_reasons' => $this->narrowLosses(SalesIntelligence::lossReasons($this->salesFilters($share, $window)->cohort()), $chosen[$section] ?? null)],
                'sales_funnel' => $out + ['sales_funnel' => [
                    'stages' => $this->narrow($this->funnel($share, $window, $money, $audience), $chosen[$section] ?? null, ['key', 'count', 'definition', 'href', 'previous']),
                    // Why people were lost travels only when "reasons" is among the chosen figures (or nothing was chosen).
                    'losses' => ($chosen[$section] ?? null) === null || in_array('reasons', $chosen[$section], true)
                        ? SalesIntelligence::lossReasons($this->salesFilters($share, $window)->cohort())
                        : null,
                ]],
                'automation_share' => $out + ['automation_share' => $this->narrowAutomationShare(SalesIntelligence::automationShare($this->salesFilters($share, $window)), $chosen[$section] ?? null)],
                'quality' => $out + ['quality' => AnalyticsBoards::quality(
                    $window['from'], $window['to'], $share->compare ? $window['prev_from'] : null, $share->compare ? $window['prev_to'] : null,
                    (string) ($share->filters['level'] ?? 'source'), $this->breakdownFilters($share), $money, $earnings, $chosen[$section] ?? null,
                )],
                'marketing_sales' => $out + ['marketing_sales' => AnalyticsBoards::marketingSales(
                    $window['from'], $window['to'], $share->compare ? $window['prev_from'] : null, $share->compare ? $window['prev_to'] : null,
                    (string) ($share->filters['group'] ?? 'platform'), $this->breakdownFilters($share), $money, $earnings, $chosen[$section] ?? null,
                )],
                'real_estate' => $out + ['real_estate' => $this->realEstate($share, $window, $money, $earnings, $chosen[$section] ?? null)],
                'content' => $out + ['content' => $this->narrow($this->content($share, $window, $money), $chosen[$section] ?? null, ['name', 'platform'])],
                'breakdown' => $out + ['breakdown' => $this->breakdown($share, $window, $audience, $chosen[$section] ?? null)],
                'ads' => $out + ['ads' => $this->narrow($this->adRows($share, $window, $money), $chosen[$section] ?? null, ['name', 'platform'])],
                'forms' => $out + ['forms' => $this->narrow($this->formRows($share, $window), $chosen[$section] ?? null, ['name'])],
                'ad_comparison' => $out + ['ad_comparison' => $this->narrow($this->adComparison($share, $window, $money), ($chosen[$section] ?? null) === null ? null : array_merge($chosen[$section], array_map(fn (string $m) => 'previous_'.$m, $chosen[$section])), ['name', 'platform'])],
                'site' => $out + ['site' => $this->narrow($this->site($share, $window), $chosen[$section] ?? null, ['name', 'channel'])],
                'decision_metrics' => $out + ['decision_metrics' => $this->decision($share, $window, $money, $earnings, $chosen[$section] ?? null)],
                'statement' => $out + ['statement' => $this->statement($share, $window)],
                'insights', 'recommendations' => $this->findings($out, $share, $section, $window, $money, $currency, $audience),
                default => $out,
            };
        }

        $share = $whole;

        return $out;
    }

    /**
     * The period a section covers and the one before it, the same length.
     *
     * @return array{from:CarbonImmutable,to:CarbonImmutable,days:int,prev_from:CarbonImmutable,prev_to:CarbonImmutable}
     */
    private function window(ReportShare $share, ?int $days): array
    {
        if (isset($share->filters['from'], $share->filters['to'])) {
            // Chosen dates stay the chosen dates, whatever a section's own period says.
            $from = CarbonImmutable::parse($share->filters['from'], WorkspaceDay::zone())->startOfDay();
            $to = CarbonImmutable::parse($share->filters['to'], WorkspaceDay::zone())->endOfDay();
            $days = (int) $from->diffInDays($to->startOfDay()) + 1;
        } else {
            $days = max(1, $days ?? $share->days);
            $to = WorkspaceDay::today()->endOfDay();
            $from = $to->subDays($days - 1)->startOfDay();
        }
        $prevTo = $from->subDay()->endOfDay();

        return ['from' => $from, 'to' => $to, 'days' => $days, 'prev_from' => $prevTo->subDays($days - 1)->startOfDay(), 'prev_to' => $prevTo];
    }

    /** @return array<string,mixed> CampaignRevenue for a window (or the one before it) */
    private function revenue(ReportShare $share, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->engine[WorkspaceDay::date($from).'|'.WorkspaceDay::date($to)] ??= (new CampaignRevenue(null))->build($from, $to, $share->project_id);
    }

    /**
     * The platforms a reader may narrow this report to: the owner's own choice when there is one, otherwise the
     * platforms this report's project and partner have ever had a lead from. Run inside the report's tenant.
     *
     * @return list<string>
     */
    public function platformOptions(ReportShare $share): array
    {
        if ($this->platformsOf($share) !== []) {
            return $this->platformsOf($share);
        }

        return Lead::query()->reorder()->whereNotNull('leads.platform')
            ->when($share->project_id, fn ($q) => $q->where('leads.project_id', $share->project_id))
            ->when($share->partner_id, fn ($q) => $q->where('leads.partner_id', $share->partner_id))
            ->distinct()->orderBy('leads.platform')->pluck('leads.platform')
            ->map(fn ($p) => $p instanceof \BackedEnum ? $p->value : (string) $p)->values()->all();
    }

    /** @return list<string> the platforms this report is narrowed to; none means all of them */
    /**
     * The share as one component sees it: the report's own platform narrowing, cut further by the component's own
     * sources. A component asking for platforms the report excluded keeps the report's view, never widens it.
     *
     * @param  list<string>|null  $sources
     */
    private function scoped(ReportShare $share, ?array $sources): ReportShare
    {
        if ($sources === null) {
            return $share;
        }

        $whole = $this->platformsOf($share);
        $use = $whole === [] ? $sources : array_values(array_intersect($whole, $sources));

        if ($use === []) {
            return $share;
        }

        $view = clone $share;
        $view->filters = array_merge((array) $share->filters, ['platforms' => $use]);

        return $view;
    }

    /**
     * The ads that brought people in the window, best first. Ads belong to the workspace's ad accounts and carry no
     * project, so a report cut to one project has no ad list rather than the whole workspace's. Cost leaves with the
     * cost section.
     *
     * @return list<array<string,mixed>>
     */
    private function content(ReportShare $share, array $window, bool $money): array
    {
        $rows = $this->contentRows($share, $window, $money);

        return $this->withPrevious($share, array_slice($rows, 0, 20), fn (array $w) => $this->contentRows($share, $w, $money), $window, ['name', 'platform']);
    }

    /** @return list<array<string,mixed>> every ad's row for one window (the same rows for this period and the one before) */
    private function contentRows(ReportShare $share, array $window, bool $money): array
    {
        if ($share->project_id || $share->partner_id || $this->ownerOf($share)) {
            return [];
        }

        $platforms = $this->platformsOf($share);
        $rows = collect(app(CreativePerformance::class)->rows(max(1, min(90, (int) $window['days'])), null, null, CarbonImmutable::instance($window['to'])))
            ->when($platforms !== [], fn ($c) => $c->whereIn('platform', $platforms));

        return $rows->map(fn (array $r) => array_intersect_key($r, array_flip(array_filter([
            'name', 'platform', 'leads', 'qualified', 'won', 'ctr', 'fatigue', $money ? 'spend' : null, $money ? 'cpql' : null,
        ]))))->values()->all();
    }

    /**
     * The report's leads cut by one dimension (a column or one of the workspace's own choice fields, `filters.dimension`), each
     * value with its count, its share and, when the report compares, the count a period earlier: absent (null) when nothing
     * carried that value then, never a made-up zero. The workspace's own readers get each value's list; a public reader gets counts only.
     *
     * @param  list<string>|null  $metrics
     * @return array<string,mixed>
     */
    private function breakdown(ReportShare $share, array $window, string $audience, ?array $metrics): array
    {
        $dimension = (string) ($share->filters['dimension'] ?? 'platform');
        $engine = app(LeadBreakdown::class);
        $carry = $audience === 'team' ? ['date_from' => $window['from']->toDateString(), 'date_to' => $window['to']->toDateString()] : null;
        // Outside the workspace a group under the threshold is never shown, in this period or the one before.
        $hide = $audience === 'team' ? null : LeadBreakdown::HIDE_BELOW;
        $now = $engine->cut($this->leads($share, $window), $dimension, $carry, $hide) ?? ['dimension' => $dimension, 'total' => 0, 'rows' => []];
        $before = $share->compare ? $engine->cut($this->leads($share, $window, true), $dimension, null, $hide) : null;
        $was = $before === null ? null : collect($before['rows'])->mapWithKeys(fn (array $r) => [(string) ($r['value'] ?? "\0none") => $r['count']]);

        $rows = array_map(function (array $row) use ($was, $metrics) {
            if ($was !== null) {
                $row['previous'] = $was->get((string) ($row['value'] ?? "\0none"));
            }

            return $metrics === null ? $row : array_intersect_key($row, array_flip(array_merge(['value', 'href'], $metrics)));
        }, $now['rows']);

        return ['dimension' => $now['dimension'], 'total' => $now['total'], 'rows' => $rows] + ($was !== null ? ['previous_total' => $before['total']] : []);
    }

    /**
     * The ads that brought leads in the window, one row each: how many, how many qualified, how many were won, and (cost on)
     * what the ad spent. Counted from the report's own leads, so a link cut to one project carries only that project's ads, and
     * spend is read inside the same project, so an ad account shared across projects never lends one project's spend to another.
     *
     * @return list<array<string,mixed>>
     */
    private function adRows(ReportShare $share, array $window, bool $money, bool $previous = false): array
    {
        if ($share->partner_id || $this->ownerOf($share)) {
            return [];
        }

        $counts = $this->leads($share, $window, $previous)->whereNotNull('leads.ad_ref_id')
            ->selectRaw('leads.ad_ref_id as ad_id, '.LeadFunnel::aggregateSelect(['leads', 'qualified', 'won']))
            ->groupBy('leads.ad_ref_id')->orderByDesc('leads')->limit(30)->toBase()->get();

        if ($counts->isEmpty()) {
            return [];
        }

        $ids = $counts->pluck('ad_id')->all();
        $ads = Ad::query()->whereIn('id', $ids)->with('campaign:id,platform')->get(['id', 'name', 'campaign_id'])->keyBy('id');
        [$from, $to] = $previous ? [$window['prev_from'], $window['prev_to']] : [$window['from'], $window['to']];
        $spend = $money
            ? MetricSnapshot::query()->whereIn('ad_id', $ids)->whereBetween('date', [WorkspaceDay::date($from), WorkspaceDay::date($to)])
                ->when($share->project_id, fn ($q) => $q->where('project_id', $share->project_id))
                ->selectRaw('ad_id, sum(spend_minor) as spend')->groupBy('ad_id')->pluck('spend', 'ad_id')
            : collect();

        return $counts->map(function (object $r) use ($ads, $spend, $money) {
            $ad = $ads->get($r->ad_id);
            $platform = $ad?->campaign?->platform;
            $cost = $spend->get($r->ad_id);
            $row = [
                'name' => $ad?->name ?? '—',
                'platform' => $platform instanceof \BackedEnum ? $platform->value : (string) $platform,
                'leads' => (int) $r->leads, 'qualified' => (int) $r->qualified, 'won' => (int) $r->won,
            ];

            if ($money) {
                $row['spend'] = $cost === null ? null : round(((int) $cost) / 100, 2);
                $row['cpl'] = $cost !== null && $r->leads > 0 ? round(((int) $cost) / $r->leads / 100, 2) : null;
            }

            return $row;
        })->values()->all();
    }

    /**
     * The same ads against the period before: each figure with its earlier value beside it, "previous_<figure>". An ad
     * that had no leads earlier shows an absent earlier value, never a zero.
     *
     * @return list<array<string,mixed>>
     */
    private function adComparison(ReportShare $share, array $window, bool $money): array
    {
        $now = $this->adRows($share, $window, $money);

        if ($now === []) {
            return [];
        }

        $before = collect($this->adRows($share, $window, $money, true))->keyBy(fn (array $r) => $r['platform'].'|'.$r['name']);

        return array_map(function (array $row) use ($before) {
            $was = $before->get($row['platform'].'|'.$row['name']);
            $out = $row;

            foreach (array_diff(array_keys($row), ['name', 'platform']) as $figure) {
                $out['previous_'.$figure] = $was[$figure] ?? null;
            }

            return $out;
        }, $now);
    }

    /**
     * The forms that brought leads in the window: leads, qualified, won, from the leads' own form. Counts only, and never what
     * anybody typed. A report cut to one project carries only that project's forms.
     *
     * @return list<array<string,mixed>>
     */
    private function formRows(ReportShare $share, array $window): array
    {
        if ($share->partner_id || $this->ownerOf($share)) {
            return [];
        }

        $counts = $this->leads($share, $window)->whereNotNull('leads.landing_form_id')
            ->selectRaw('leads.landing_form_id as form_id, '.LeadFunnel::aggregateSelect(['leads', 'qualified', 'won']))
            ->groupBy('leads.landing_form_id')->orderByDesc('leads')->limit(30)->toBase()->get();

        if ($counts->isEmpty()) {
            return [];
        }

        $names = LandingForm::query()->whereIn('id', $counts->pluck('form_id')->all())->pluck('name', 'id');

        return $counts->map(fn (object $r) => [
            'name' => (string) ($names->get($r->form_id) ?? '—'),
            'leads' => (int) $r->leads, 'qualified' => (int) $r->qualified, 'won' => (int) $r->won,
        ])->values()->all();
    }

    /**
     * The tracking links, by what arrived through them in the window, within the report's project.
     *
     * @return list<array<string,mixed>>
     */
    private function site(ReportShare $share, array $window): array
    {
        return $this->withPrevious($share, $this->siteRows($share, $window, false), fn (array $w) => $this->siteRows($share, $w, true), $window, ['name', 'channel']);
    }

    /** @return list<array<string,mixed>> `$closed` bounds the period at its last day (the earlier period must not read today's traffic) */
    private function siteRows(ReportShare $share, array $window, bool $closed): array
    {
        if ($share->partner_id || $this->ownerOf($share)) {
            return [];
        }

        $links = TrackingLink::query()
            ->when($share->project_id, fn ($q) => $q->where('project_id', $share->project_id))
            ->latest('id')->limit(100)->get(['id', 'name', 'channel']);
        $stats = app(LinkStats::class)->for($links->pluck('id')->all(), Carbon::instance($window['from']), $closed ? Carbon::instance($window['to'])->endOfDay() : null);

        $rows = $links->map(fn (TrackingLink $l) => [
            'name' => $l->name, 'channel' => $l->channel,
            'clicks' => $stats[$l->id]['clicks'], 'visitors' => $stats[$l->id]['visitors'], 'leads' => $stats[$l->id]['leads'],
            'qualified' => $stats[$l->id]['qualified'], 'won' => $stats[$l->id]['won'],
        ])->filter(fn (array $r) => $r['clicks'] + $r['leads'] > 0)->sortByDesc(fn (array $r) => [$r['qualified'], $r['leads'], $r['clicks']]);

        return ($closed ? $rows : $rows->take(20))->values()->all();
    }

    private function platformsOf(ReportShare $share): array
    {
        return array_values((array) ($share->filters['platforms'] ?? []));
    }

    /** @return Builder<Lead> every lead that arrived in the window, within the report's project and partner */
    private function leads(ReportShare $share, array $window, bool $previous = false): Builder
    {
        [$from, $to] = $previous ? [$window['prev_from'], $window['prev_to']] : [$window['from'], $window['to']];

        return Lead::query()->reorder()->whereBetween('leads.created_at', [$from, $to])
            ->when($share->project_id, fn ($q) => $q->where('leads.project_id', $share->project_id))
            ->when($share->partner_id, fn ($q) => $q->where('leads.partner_id', $share->partner_id))
            ->when($this->platformsOf($share), fn ($q, $platforms) => $q->whereIn('leads.platform', $platforms))
            ->when($this->ownerOf($share), fn ($q, $owner) => $q->where('leads.assigned_to', $owner));
    }

    /**
     * What the quality and marketing sections narrow by: the report's platforms and project, its partner, and (analytics
     * screen only) one person.
     *
     * @return array{platforms?: list<string>, project_id?: int, owner?: int, partner_id?: int}
     */
    private function breakdownFilters(ReportShare $share): array
    {
        return array_filter([
            'platforms' => $this->platformsOf($share) ?: null,
            'project_id' => $share->project_id,
            'owner' => $this->ownerOf($share),
            'partner_id' => $share->partner_id,
        ]);
    }

    /**
     * One person's leads only. Set by the team's own analytics screen on an unsaved share; a stored share can never
     * carry it (the form accepts only from, to and platforms), so a link never narrows to a person.
     */
    private function ownerOf(ReportShare $share): ?int
    {
        return isset($share->filters['owner']) ? (int) $share->filters['owner'] : null;
    }

    /**
     * The headline figures of one window. Volumes and revenue are every lead that arrived, whatever
     * brought it; costs divide the campaign spend by those.
     *
     * @return array<string,int|float|null>
     */
    private function figures(ReportShare $share, array $window, bool $previous): array
    {
        $counts = LeadFunnel::counts($this->leads($share, $window, $previous))['steps'];
        $earned = round(((int) $this->leads($share, $window, $previous)->where('leads.status', 'won')->sum('deal_value_minor')) / 100, 2);
        [$from, $to] = $previous ? [$window['prev_from'], $window['prev_to']] : [$window['from'], $window['to']];
        $spend = $this->spend($share, $from, $to);

        return [
            'leads' => $counts['leads'], 'interested' => $counts['interested'], 'visits' => $counts['visit'], 'reservations' => $counts['reservation'], 'won' => $counts['won'],
            'spend' => $spend,
            'cpl' => $spend !== null && $counts['leads'] > 0 ? round($spend / $counts['leads'], 2) : null,
            'cac' => $spend !== null && $counts['won'] > 0 ? round($spend / $counts['won'], 2) : null,
            'roas' => $spend !== null && $spend > 0 ? round($earned / $spend, 2) : null,
            'revenue' => $earned,
        ];
    }

    private function spend(ReportShare $share, CarbonImmutable $from, CarbonImmutable $to): ?float
    {
        $engine = $this->revenue($share, $from, $to);
        $platforms = $this->platformsOf($share);

        if ($platforms === []) {
            return $engine['totals']['spend'];
        }

        $known = collect($engine['mix']['platforms'])->whereIn('key', $platforms)->pluck('spend')->filter(fn ($v) => $v !== null);

        return $known->isEmpty() ? null : (float) $known->sum();
    }

    /**
     * The decision metrics of the window's cohort, by the one definition (`DecisionMetrics`). Cost figures come only with
     * the cost section and revenue only with the revenue section; an owner's choice of figures only narrows.
     *
     * @param  list<string>|null  $metrics
     * @return array<string,mixed>
     */
    private function decision(ReportShare $share, array $window, bool $money, bool $earnings, ?array $metrics): array
    {
        $engine = $this->revenue($share, $window['from'], $window['to']);
        $spend = $this->spend($share, $window['from'], $window['to']);
        $terms = ['from' => $window['from']->toDateString(), 'to' => $window['to']->toDateString(), 'timezone' => (string) ($share->tenant?->settings?->timezone ?: 'UTC'), 'currency' => $share->tenant?->settings?->currency ?? 'SAR'];
        $out = DecisionMetrics::summary($this->leads($share, $window), $spend !== null && $spend > 0 ? $spend : null, (bool) ($engine['totals']['mixed_currencies'] ?? false), $money, $earnings, $terms);

        if ($share->compare) {
            // The earlier period by the same definition and the same money gates; a period with no accepted leads is null, never zero.
            $was = $this->leads($share, $window, true);
            $earlier = DecisionMetrics::counts(clone $was);
            $spendBefore = $this->spend($share, $window['prev_from'], $window['prev_to']);
            $shaped = DecisionMetrics::shape($earlier, $spendBefore !== null && $spendBefore > 0 ? $spendBefore : null, (bool) ($engine['totals']['mixed_currencies'] ?? false), $money, $earnings);
            $out['previous'] = $earlier['eligible'] > 0 ? ['metrics' => $shaped['metrics'], 'counts' => $shaped['counts']] : null;
        }

        if ($metrics !== null) {
            $out['metrics'] = array_intersect_key($out['metrics'], array_flip($metrics));
            $out['counts'] = array_intersect_key($out['counts'], array_flip(array_merge($metrics, ['eligible'])));
        }

        if ($metrics !== null && isset($out['previous'])) {
            $out['previous'] = ['metrics' => array_intersect_key($out['previous']['metrics'], array_flip($metrics)), 'counts' => array_intersect_key($out['previous']['counts'], array_flip(array_merge($metrics, ['eligible'])))];
        }

        return $out;
    }

    private const KPI_KEYS = [
        'kpi_volume' => ['leads', 'interested', 'visits', 'reservations', 'won'],
        // A cost nobody has entered is null — a dash on the page, not a zero.
        'kpi_cost' => ['spend', 'cpl', 'cac', 'roas'],
        'kpi_revenue' => ['revenue'],
    ];

    /**
     * Each group of figures is added only if its section is on: a missing key is how a hidden number
     * stays hidden. When the report compares, the same figures a period earlier come beside them.
     *
     * @param  array<string,mixed>  $out
     * @return array<string,mixed>
     */
    private function kpis(array $out, ReportShare $share, string $section, array $window, ?array $metrics = null): array
    {
        $keys = array_flip($metrics === null ? self::KPI_KEYS[$section] : array_values(array_intersect(self::KPI_KEYS[$section], $metrics)));
        $out['kpis'] = ($out['kpis'] ?? []) + array_intersect_key($this->figures($share, $window, false), $keys);

        if ($share->compare) {
            $out['previous'] = ($out['previous'] ?? []) + array_intersect_key($this->figures($share, $window, true), $keys);
        }

        return $out;
    }

    /**
     * What a row can show a period earlier: its counts, its money and its averages. Only what the row itself carries is
     * repeated, so a metric the report hides (money for a reader who may not see it, a metric turned off in the section's
     * settings) is hidden in its earlier value too.
     */
    private const COMPARED = ['leads', 'contacted', 'qualified', 'interested', 'visits', 'reservations', 'won', 'spend', 'revenue', 'cpl', 'cac', 'roas', 'response_minutes', 'score', 'clicks', 'visitors', 'cpql'];

    /**
     * Each row of a ranked board with the same counts a period earlier, as `previous`. Only when the report compares: with
     * comparison off the key is not in the response at all. Only the counts the row itself carries are repeated (a figure the
     * report hides is hidden in its earlier value too), a row that did not exist then has null, and a period with no leads at
     * all is null everywhere, never zero.
     *
     * @param  list<array<string,mixed>>  $rows  already narrowed to what the report may show
     * @param  callable(array<string,mixed>):list<array<string,mixed>>  $build  the same rows for another window
     * @param  array<string,mixed>  $window
     * @param  list<string>  $identity  the keys that say which row is which
     * @return list<array<string,mixed>>
     */
    private function withPrevious(ReportShare $share, array $rows, callable $build, array $window, array $identity): array
    {
        if (! $share->compare) {
            return array_map(fn (array $row) => array_diff_key($row, ['__ref' => 0]), $rows);
        }

        $before = $build(['from' => $window['prev_from'], 'to' => $window['prev_to']] + $window);
        $by = fn (array $row) => implode('|', array_map(fn (string $k) => (string) ($row[$k] ?? ''), $identity));
        $index = collect($before)->keyBy($by);

        return array_map(function (array $row) use ($index, $by) {
            $was = $index->get($by($row));
            $row['previous'] = [];

            foreach (self::COMPARED as $metric) {
                if (array_key_exists($metric, $row)) {
                    $row['previous'][$metric] = $was === null ? null : ($was[$metric] ?? null);
                }
            }

            return array_diff_key($row, ['__ref' => 0]);
        }, $rows);
    }

    /**
     * Keeps only the figures an owner chose on each row, plus the fields that say what the row is. Narrowing is the
     * whole job: a figure that was already withheld stays withheld, and nothing is ever added.
     *
     * @param  list<array<string,mixed>>  $rows
     * @param  list<string>|null  $metrics
     * @param  list<string>  $identity
     * @return list<array<string,mixed>>
     */
    private function narrow(array $rows, ?array $metrics, array $identity): array
    {
        if ($metrics === null) {
            return $rows;
        }

        $keep = array_flip(array_merge($identity, $metrics));

        return array_map(fn (array $row) => array_intersect_key($row, $keep), $rows);
    }

    /** @param array<string,mixed> $out @param list<string>|null $metrics @return array<string,mixed> */
    private function narrowTrend(array $out, ?array $metrics): array
    {
        foreach (['trend', 'previous_trend'] as $key) {
            if (isset($out[$key])) {
                $out[$key] = $this->narrow($out[$key], $metrics, ['date']);
            }
        }

        return $out;
    }

    /**
     * The period-against-period board: each figure the report is allowed to carry, this period and the one
     * before, as raw numbers. Costs come only with the cost section and revenue only with the revenue section.
     * A figure with no earlier value is null — never zero — so the page can say "—" rather than invent a fall.
     *
     * @param  list<string>|null  $metrics
     * @return list<array{key:string,current:int|float|null,previous:int|float|null}>
     */
    private function comparison(ReportShare $share, array $window, bool $money, bool $earnings, ?array $metrics): array
    {
        $keys = array_merge(self::KPI_KEYS['kpi_volume'], $money ? self::KPI_KEYS['kpi_cost'] : [], $earnings ? self::KPI_KEYS['kpi_revenue'] : []);
        $now = $this->figures($share, $window, false);
        $before = $this->figures($share, $window, true);

        return collect($keys)->when($metrics !== null, fn ($c) => $c->filter(fn (string $k) => in_array($k, $metrics, true)))
            ->map(fn (string $k) => ['key' => $k, 'current' => $now[$k] ?? null, 'previous' => $before[$k] ?? null])->values()->all();
    }

    /** The filters every sales-intelligence figure of this report is computed under. */
    private function salesFilters(ReportShare $share, array $window, bool $previous = false): SalesFilters
    {
        [$from, $to] = $previous ? [$window['prev_from'], $window['prev_to']] : [$window['from'], $window['to']];

        return new SalesFilters($from, $to, $share->project_id, $share->partner_id, $this->platformsOf($share), $this->ownerOf($share));
    }

    /**
     * The sales-intelligence headline: conversion, quality, speed, cycle, cost per lead and per opportunity, value.
     * Costs and revenue are computed only when their sections are on, so a report without them never has them.
     *
     * @param  list<string>|null  $metrics
     * @return array{figures:array<string,int|float|null>,previous:?array<string,int|float|null>}
     */
    private function salesIntel(ReportShare $share, array $window, bool $money, bool $earnings, ?array $metrics): array
    {
        $pick = fn (array $figures) => $metrics === null ? $figures : array_intersect_key($figures, array_flip($metrics));

        return [
            'figures' => $pick(SalesIntelligence::figures($this->salesFilters($share, $window)->cohort(), $money ? $this->spend($share, $window['from'], $window['to']) : null, $money, $earnings)),
            'previous' => $share->compare
                ? $pick(SalesIntelligence::figures($this->salesFilters($share, $window, true)->cohort(), $money ? $this->spend($share, $window['prev_from'], $window['prev_to']) : null, $money, $earnings))
                : null,
        ];
    }

    /**
     * The real-estate sales report inside a shared or saved report: the same engine as the analytics screen.
     * The cost and value blocks exist only when their sections are on; a chosen subset hides the rest server-side.
     *
     * @param  list<string>|null  $metrics
     * @return array<string,mixed>
     */
    private function realEstate(ReportShare $share, array $window, bool $money, bool $earnings, ?array $metrics): array
    {
        $data = RealEstateReport::build(
            $this->salesFilters($share, $window), $money ? $this->spend($share, $window['from'], $window['to']) : null, $money, $earnings,
        );

        // Confirmed figures follow the same permissions as the rest of the money: removed from the data, not only hidden.
        if (! $money) {
            unset($data['confirmed']['cost']);
        }

        if (! $earnings) {
            unset($data['confirmed']['revenue']);
            unset($data['money']['reserved_value'], $data['money']['revenue'], $data['money']['unpriced_sales']);
            $strip = fn (array $rows) => array_map(fn (array $row) => array_diff_key($row, array_flip(['revenue', 'avg_deal', 'reserved_value'])), $rows);
            $data['sources'] = $strip($data['sources']);
            $data['projects'] = $strip($data['projects']);
        }

        if ($share->compare) {
            // Counts and rates only: no money, so nothing here needs a gate. A period with no leads is null.
            $was = LeadFunnel::full(clone $this->salesFilters($share, $window, true)->cohort());
            $data['previous'] = ($was['leads'] ?? 0) > 0 ? ['funnel' => $was, 'rates' => [
                'qualification' => LeadCounters::rate($was['qualified'], $was['leads']),
                'visit_booked' => LeadCounters::rate($was['appointment'], $was['qualified']),
                'visit_done' => LeadCounters::rate($was['visit'], $was['appointment']),
                'reservation' => LeadCounters::rate($was['reservation'], $was['visit']),
                'sale' => LeadCounters::rate($was['won'], $was['reservation']),
            ]] : null;
        }

        if (empty($data['confirmed'])) {
            unset($data['confirmed']);
        }

        if ($metrics === null) {
            return $data;
        }

        $kept = array_intersect_key($data, array_flip($metrics) + ['stall_days' => 1, 'previous' => 1]);

        // The earlier period carries only the blocks the report still shows.
        if (isset($kept['previous'])) {
            $kept['previous'] = array_intersect_key($kept['previous'], array_flip($metrics));
        }

        return $kept;
    }

    /**
     * The same figures by source, campaign and person. A person's row has no cost: spend belongs to a campaign.
     *
     * @param  list<string>|null  $metrics
     * @return array<string,list<array<string,mixed>>>
     */
    private function salesBreakdown(ReportShare $share, array $window, bool $money, bool $earnings, ?array $metrics): array
    {
        $cohort = $this->salesFilters($share, $window)->cohort();
        $spend = SalesIntelligence::spendMaps($this->revenue($share, $window['from'], $window['to']), $this->platformsOf($share));
        $maps = ['platform' => $spend['platform'], 'campaign' => $spend['campaign'], 'rep' => []];

        return collect(SalesIntelligence::DIMENSIONS)->mapWithKeys(fn (string $by) => [
            $by => $this->narrow(SalesIntelligence::breakdown($cohort, $by, $maps[$by], $money, $earnings), $metrics, ['key', 'label', 'platform']),
        ])->all();
    }

    /** @param array<string,mixed> $share @param list<string>|null $metrics @return array<string,mixed> */
    /** @param array<string,mixed> $losses @param list<string>|null $metrics @return array<string,mixed> */
    private function narrowLosses(array $losses, ?array $metrics): array
    {
        if ($metrics === null) {
            return $losses;
        }

        $losses['rows'] = $this->narrow($losses['rows'] ?? [], $metrics, ['key', 'label']);

        return $losses;
    }

    private function narrowAutomationShare(array $share, ?array $metrics): array
    {
        if ($metrics === null) {
            return $share;
        }

        // The estimate always travels with its assumption: a time-saved figure with no weights stated is a claim.
        $keep = array_merge($metrics, in_array('estimated_minutes', $metrics, true) ? ['estimated_actions', 'estimate', 'assumption'] : []);

        return array_intersect_key($share, array_flip($keep));
    }

    /** @return list<array<string,mixed>> */
    private function funnel(ReportShare $share, array $window, bool $money, string $audience = 'public'): array
    {
        $counts = LeadFunnel::full($this->leads($share, $window));
        $spend = $this->spend($share, $window['from'], $window['to']);
        $previous = null;
        // The period before is read only when the report compares: with comparison off the response carries no earlier figure at all.
        $before = $share->compare ? LeadFunnel::full($this->leads($share, $window, true)) : null;

        return collect(LeadFunnel::FULL_STEPS)->map(function (string $step) use ($share, $window, $counts, &$previous, $money, $spend, $audience, $before) {
            $count = $counts[$step];
            $row = [
                'key' => $step === 'visit' ? 'visits' : ($step === 'reservation' ? 'reservations' : $step),
                'count' => $count,
                'rate' => $counts['leads'] > 0 ? round($count / $counts['leads'] * 100, 1) : null,
                'lost' => $previous !== null && $previous > 0 ? round(($previous - $count) / $previous * 100, 1) : null,
            ] + ($money ? ['cost' => $spend !== null && $count > 0 ? round($spend / $count, 2) : null] : [])
                // A period with no leads at all is "nothing to compare" (null, shown as a dash), never a zero.
                + ($before !== null ? ['previous' => ($before['leads'] ?? 0) > 0 ? (int) $before[$step] : null] : []);
            // The step's definition travels in the report itself (a link has no session to read /kpis with); the list it opens
            // only for the team, because a person with the link cannot open the workspace's leads.
            if ($kpi = KpiRegistry::find($step, 'step')) {
                $row['definition'] = $kpi['formula'];
                if ($audience === 'team' && ! $share->partner_id && ! $this->ownerOf($share)) {
                    // The list carries the report's own slice (period, project, sources), or its length would not be the count.
                    $row['href'] = $kpi['href'].'&'.http_build_query(array_filter([
                        'date_from' => $window['from']->toDateString(), 'date_to' => $window['to']->toDateString(),
                        'project_id' => $share->project?->uuid, 'platform' => $this->platformsOf($share) ?: null,
                    ]), '', '&', PHP_QUERY_RFC3986);
                }
            }
            $previous = $count;

            return $row;
        })->all();
    }

    /** @return array{qualified:int,partial:int,unqualified:int,total:int,rate:?float} */
    private function qualification(ReportShare $share, array $window): array
    {
        $row = $this->leads($share, $window)->selectRaw('
            count(*) as total,
            count(*) filter (where leads.qualification_status = ?) as qualified,
            count(*) filter (where leads.qualification_status = ?) as partial', [QualificationStatus::Qualified->value, QualificationStatus::PartiallyQualified->value])->first();

        $total = (int) $row->total;

        return [
            'qualified' => (int) $row->qualified,
            'partial' => (int) $row->partial,
            'unqualified' => $total - (int) $row->qualified - (int) $row->partial,
            'total' => $total,
            'rate' => $total > 0 ? round((int) $row->qualified / $total * 100, 1) : null,
        ];
    }

    /** @return array<string,mixed> */
    private function visits(ReportShare $share, array $window): array
    {
        $visits = fn () => Appointment::query()->reorder()->whereBetween('appointments.scheduled_at', [$window['from'], $window['to']])
            ->whereHas('lead', fn ($l) => $l->when($share->project_id, fn ($q) => $q->where('leads.project_id', $share->project_id))->when($share->partner_id, fn ($q) => $q->where('leads.partner_id', $share->partner_id))->when($this->platformsOf($share), fn ($q, $p) => $q->whereIn('leads.platform', $p)));

        $row = $visits()->selectRaw("
            count(*) filter (where appointments.status in ('confirmed','rescheduled','scheduled')) as booked,
            count(*) filter (where appointments.status = 'completed') as completed,
            count(*) filter (where appointments.status = 'no_show') as no_show,
            count(*) filter (where appointments.status = 'cancelled') as cancelled")->first();

        $done = (int) $row->completed;
        $resolved = $done + (int) $row->no_show;
        $byDay = $visits()->where('appointments.status', 'completed')->selectRaw('appointments.scheduled_at::date as day, count(*) as n')->groupBy('day')->orderBy('day')->get()
            ->map(fn ($r) => ['date' => (string) $r->day, 'count' => (int) $r->n])->all();

        return [
            'booked' => (int) $row->booked, 'completed' => $done, 'no_show' => (int) $row->no_show, 'cancelled' => (int) $row->cancelled,
            'completion_rate' => $resolved > 0 ? round($done / $resolved * 100, 1) : null,
            'by_day' => $byDay,
        ];
    }

    /** @return array<string,mixed> */
    private function reservations(ReportShare $share, array $window): array
    {
        $row = Reservation::query()->reorder()->whereBetween('reservations.created_at', [$window['from'], $window['to']])
            ->whereHas('lead', fn ($l) => $l->when($share->project_id, fn ($q) => $q->where('leads.project_id', $share->project_id))->when($share->partner_id, fn ($q) => $q->where('leads.partner_id', $share->partner_id))->when($this->platformsOf($share), fn ($q, $p) => $q->whereIn('leads.platform', $p)))
            ->selectRaw("
                count(*) filter (where reservations.status = 'pending') as pending,
                count(*) filter (where reservations.status = 'confirmed') as confirmed,
                count(*) filter (where reservations.status = 'converted') as converted,
                count(*) filter (where reservations.status in ('cancelled','expired')) as cancelled")->first();

        $steps = LeadFunnel::counts($this->leads($share, $window))['steps'];
        $held = (int) $row->pending + (int) $row->confirmed + (int) $row->converted;

        return [
            'pending' => (int) $row->pending, 'confirmed' => (int) $row->confirmed, 'converted' => (int) $row->converted, 'cancelled' => (int) $row->cancelled,
            // Of the people who saw a unit, how many held one.
            'conversion_rate' => $steps['visit'] > 0 ? round(min(100, $held / $steps['visit'] * 100), 1) : null,
        ];
    }

    /**
     * The daily trend; compared with the period before, day by day, when the report compares.
     *
     * @param  array<string,mixed>  $out
     * @return array<string,mixed>
     */
    private function trend(array $out, ReportShare $share, array $window, bool $money, bool $earnings): array
    {
        $revenue = $this->revenue($share, $window['from'], $window['to']);
        $days = $this->dailyFigures($this->leads($share, $window));
        $spent = collect($revenue['trend'])->pluck('spend', 'date');
        $money = $money && $this->platformsOf($share) === [];

        $out['trend'] = collect($revenue['trend'])->map(function (array $day) use ($days, $spent, $money, $earnings) {
            $r = $days->get($day['date']);

            return ['date' => $day['date'], 'leads' => (int) ($r->leads ?? 0), 'interested' => (int) ($r->interested ?? 0), 'visits' => (int) ($r->visits ?? 0), 'reservations' => (int) ($r->reservations ?? 0), 'won' => (int) ($r->won ?? 0)]
                + ($money ? ['spend' => $spent[$day['date']] ?? 0] : [])
                + ($earnings ? ['revenue' => round(((int) ($r->revenue ?? 0)) / 100, 2)] : []);
        })->all();

        if ($share->compare) {
            $before = $this->dailyFigures($this->leads($share, $window, true));
            $prevRevenue = $this->revenue($share, $window['prev_from'], $window['prev_to']);
            $prevSpent = collect($prevRevenue['trend'])->pluck('spend', 'date');

            $out['previous_trend'] = collect($prevRevenue['trend'])->map(function (array $day) use ($before, $prevSpent, $money, $earnings) {
                $r = $before->get($day['date']);

                return ['date' => $day['date'], 'leads' => (int) ($r->leads ?? 0), 'interested' => (int) ($r->interested ?? 0), 'visits' => (int) ($r->visits ?? 0), 'reservations' => (int) ($r->reservations ?? 0), 'won' => (int) ($r->won ?? 0)]
                    + ($money ? ['spend' => $prevSpent[$day['date']] ?? 0] : [])
                    + ($earnings ? ['revenue' => round(((int) ($r->revenue ?? 0)) / 100, 2)] : []);
            })->all();
        }

        return $out;
    }

    /** @return Collection<string,object> */
    private function dailyFigures(Builder $leads): Collection
    {
        $stage = LeadFunnel::stages();

        return $leads->selectRaw("leads.created_at::date as day, count(*) as leads,
                count(*) filter (where {$stage['interested']}) as interested,
                count(*) filter (where {$stage['visit']}) as visits,
                count(*) filter (where {$stage['reservation']}) as reservations,
                count(*) filter (where {$stage['won']}) as won,
                coalesce(sum(deal_value_minor) filter (where {$stage['won']}), 0) as revenue")
            ->groupBy('day')->get()->keyBy(fn ($r) => (string) $r->day);
    }

    /**
     * Each platform, from the funnel's own conditions: how many leads it brought and how far they got, so a platform's
     * "qualified" is the funnel's "qualified" and its leads are every lead it sent, campaign or not. With the cost and
     * revenue sections on, the campaign engine adds spend and revenue where it has them; a platform it has nothing for
     * carries neither (absent, never zero).
     *
     * @return list<array<string,mixed>>
     */
    private function platforms(ReportShare $share, array $window, bool $money, bool $earnings): array
    {
        $engine = collect($this->revenue($share, $window['from'], $window['to'])['mix']['platforms'])->keyBy('key');

        return collect($this->performanceBy($share, $window, 'leads.platform', 50))->map(function (array $row) use ($engine, $money, $earnings) {
            $spent = $engine->get($row['key'], []);

            return array_intersect_key($row + $spent, array_flip(array_filter([
                'key', 'leads', 'qualified', 'interested', 'visits', 'reservations', 'won', $money ? 'spend' : null, $earnings ? 'revenue' : null,
            ])));
        })->all();
    }

    /**
     * The campaigns the ad accounts know, plus the ones that exist only as a name on leads (a webhook, a sheet, a form):
     * those carry the funnel's counts and whatever spend somebody typed in for that name. A lead whose campaign is not an
     * ad-account campaign is not left out of the board.
     *
     * @return list<array<string,mixed>>
     */
    private function campaigns(ReportShare $share, array $window, bool $money, bool $earnings, int $limit = 20): array
    {
        $chosen = $this->platformsOf($share);
        $known = collect($this->revenue($share, $window['from'], $window['to'])['campaigns'])
            ->when($chosen !== [], fn ($rows) => $rows->whereIn('platform', $chosen));

        return $known->concat($this->namedCampaigns($share, $window))
            // `__ref` says which campaign a row is across periods (the campaign's own id; a name-only campaign has platform and name). It never leaves the server.
            ->map(fn (array $row) => $row + ['__ref' => isset($row['id']) ? 'id:'.$row['id'] : 'name:'.($row['platform'] ?? '').'|'.($row['name'] ?? '')])
            ->sortByDesc('leads')->take($limit)->map(fn (array $row) => array_intersect_key($row, array_flip(array_filter([
                '__ref', 'name', 'platform', 'leads', 'qualified', 'interested', 'visits', 'reservations', 'won',
                $money ? 'spend' : null, $money ? 'cpl' : null, $money ? 'cac' : null, ($money && $earnings) ? 'roas' : null, $earnings ? 'revenue' : null,
            ]))))->values()->all();
    }

    /**
     * Leads that carry a campaign name but no ad-account campaign, grouped by platform and name.
     *
     * @return list<array<string,mixed>>
     */
    private function namedCampaigns(ReportShare $share, array $window): array
    {
        $rows = $this->leads($share, $window)->whereNull('leads.campaign_ref_id')->whereNotNull('leads.campaign_name')
            ->selectRaw("coalesce(leads.platform, '—') as platform, leads.campaign_name as name, ".LeadFunnel::aggregateSelect(['leads', 'qualified', 'interested', 'visits', 'reservations', 'won']).',
                '.LeadFunnel::wonRevenueSelect())
            ->groupBy(DB::raw("coalesce(leads.platform, '—')"), 'leads.campaign_name')->orderByDesc('leads')->limit(40)->toBase()->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $typed = CampaignSpend::query()->whereBetween('spend_date', [$window['from']->toDateString(), $window['to']->toDateString()])
            ->whereIn('campaign_name', $rows->pluck('name')->unique()->all())
            ->selectRaw('platform, campaign_name, sum(amount_minor) as total')->groupBy('platform', 'campaign_name')->get()
            ->mapWithKeys(fn ($r) => [($r->platform instanceof \BackedEnum ? $r->platform->value : (string) $r->platform).'|'.$r->campaign_name => (int) $r->total]);

        return $rows->map(function (object $r) use ($typed) {
            $spend = $typed->get("{$r->platform}|{$r->name}");
            $revenue = round(((int) $r->revenue_minor) / 100, 2);
            $leads = (int) $r->leads;
            $won = (int) $r->won;

            return [
                'name' => (string) $r->name, 'platform' => (string) $r->platform,
                'leads' => $leads, 'qualified' => (int) $r->qualified, 'interested' => (int) $r->interested,
                'visits' => (int) $r->visits, 'reservations' => (int) $r->reservations, 'won' => $won,
                'spend' => $spend === null ? null : round($spend / 100, 2),
                'cpl' => $spend !== null && $leads > 0 ? round($spend / $leads / 100, 2) : null,
                'cac' => $spend !== null && $won > 0 ? round($spend / $won / 100, 2) : null,
                'roas' => $spend !== null && $spend > 0 && ($won === 0 || $revenue > 0) ? round($revenue / ($spend / 100), 2) : null,
                'revenue' => $revenue > 0 ? $revenue : null,
            ];
        })->all();
    }

    /**
     * Who gets the credit, counted four ways. Channels only (never a person or a link's name),
     * the top few, with revenue only where revenue is on.
     *
     * @return array{models:array<string,list<array<string,mixed>>>}
     */
    private function attribution(ReportShare $share, array $window, bool $earnings): array
    {
        return ['models' => collect(['first', 'last', 'linear', 'position'])->mapWithKeys(fn (string $model) => [
            $model => $this->withPrevious($share, $this->attributionRows($share, $model, $window, $earnings), fn (array $w) => $this->attributionRows($share, $model, $w, $earnings), $window, ['key']),
        ])->all()];
    }

    /** @return list<array<string,mixed>> the channels one attribution model credits in a window */
    private function attributionRows(ReportShare $share, string $model, array $window, bool $earnings): array
    {
        return collect(app(AttributionReport::class)->build($model, 'channel', Carbon::instance($window['from']), Carbon::instance($window['to']), $share->project_id)['rows'])->take(6)->map(fn (array $r) => array_intersect_key($r, array_flip(array_filter([
            'key', 'label', 'leads', 'interested', 'visits', 'reservations', 'won', $earnings ? 'revenue' : null,
        ]))))->values()->all();
    }

    /**
     * Who is carrying what. Names only — a link that leaves the building does not carry an email address
     * or a phone number.
     *
     * @return list<array<string,mixed>>
     */
    private function team(ReportShare $share, array $window): array
    {
        $rows = $this->performanceBy($share, $window, 'leads.assigned_to');
        $names = User::query()->whereIn('id', array_column($rows, 'key'))->pluck('name', 'id');

        // `__ref` is the person's own id: two people with the same name are two rows, here and in the period before. It never leaves the server.
        return array_map(fn (array $row) => ['__ref' => 'user:'.$row['key'], 'name' => $names[$row['key']] ?? '—'] + array_diff_key($row, ['key' => 0]), $rows);
    }

    /**
     * Where the leads came from and what became of them: how many were reached, how fast, how good they were.
     *
     * @return list<array<string,mixed>>
     */
    private function sources(ReportShare $share, array $window): array
    {
        return array_map(
            fn (array $row) => ['platform' => $row['key']] + array_diff_key($row, ['key' => 0]),
            $this->performanceBy($share, $window, 'leads.platform'),
        );
    }

    /**
     * The same figures per person or per platform. The response time is the middle one, in minutes from
     * assignment to first contact, over the leads that were contacted: none contacted is a dash, not zero.
     *
     * @return list<array<string,mixed>>
     */
    private function performanceBy(ReportShare $share, array $window, string $column, int $limit = 10): array
    {
        $stage = LeadFunnel::stages();

        return $this->leads($share, $window)->whereNotNull($column)
            ->selectRaw("{$column} as key, count(*) as leads,
                count(*) filter (where leads.first_contact_at is not null) as contacted,
                count(*) filter (where {$stage['qualified']}) as qualified,
                count(*) filter (where {$stage['interested']}) as interested,
                count(*) filter (where {$stage['visit']}) as visits,
                count(*) filter (where {$stage['reservation']}) as reservations,
                count(*) filter (where {$stage['won']}) as won,
                round(avg(leads.score)) as score,
                percentile_cont(0.5) within group (order by extract(epoch from (leads.first_contact_at - leads.assigned_at)) / 60)
                    filter (where leads.history_imported_at is null and leads.first_contact_at is not null and leads.assigned_at is not null and leads.first_contact_at >= leads.assigned_at) as response_minutes")
            ->groupBy($column)->orderByDesc('won')->orderByDesc('leads')->limit($limit)->toBase()->get()
            ->map(fn (object $r) => [
                'key' => $r->key,
                'leads' => (int) $r->leads, 'contacted' => (int) $r->contacted, 'qualified' => (int) $r->qualified,
                'interested' => (int) $r->interested, 'visits' => (int) $r->visits, 'reservations' => (int) $r->reservations, 'won' => (int) $r->won,
                'score' => $r->score === null ? null : (int) $r->score,
                'response_minutes' => $r->response_minutes === null ? null : (int) round((float) $r->response_minutes),
            ])->all();
    }

    /** How much of the talking the automation did, and how many people are waiting for a human. @return array<string,mixed> */
    private function automation(array $window): array
    {
        $row = LeadMessage::query()->reorder()->where('direction', 'outbound')->whereBetween('lead_messages.created_at', [$window['from'], $window['to']])
            ->selectRaw('count(*) filter (where lead_messages.user_id is null) as automated, count(*) filter (where lead_messages.user_id is not null) as human')->first();
        $automated = (int) $row->automated;
        $human = (int) $row->human;

        return [
            'automated' => $automated, 'human' => $human,
            'handled_pct' => ($automated + $human) > 0 ? round($automated / ($automated + $human) * 100, 1) : null,
            'needs_human' => LeadCounters::apply(Lead::query()->reorder(), 'needs_human')->count(),
        ];
    }

    /** What each platform's conversion feed is doing — states and counts, never a credential. @return list<array<string,mixed>> */
    /**
     * The management report's marketing page: what the ads cost and what each step of the way cost,
     * with the period before beside it when the report compares.
     *
     * @return array{figures:array<string,int|float|null>,previous:?array<string,int|float|null>}
     */
    private function execMarketing(ReportShare $share, array $window): array
    {
        $keys = ['spend', 'leads', 'cpl', 'qualified', 'cpql', 'interested', 'visits', 'reservations', 'cac', 'roas'];
        $pick = fn (CarbonImmutable $from, CarbonImmutable $to) => array_intersect_key($this->revenue($share, $from, $to)['totals'], array_flip($keys));

        return [
            'figures' => $pick($window['from'], $window['to']),
            'previous' => $share->compare ? $pick($window['prev_from'], $window['prev_to']) : null,
        ];
    }

    /**
     * The sales page: the whole team as one — what was assigned, how fast it was answered and how it ended.
     *
     * @return array{figures:array<string,int|float|null>,previous:?array<string,int|float|null>}
     */
    private function execSales(ReportShare $share, array $window): array
    {
        $team = new RepPerformance;

        return [
            'figures' => $team->teamSummary($window['from'], $window['to'], $share->project_id),
            'previous' => $share->compare ? $team->teamSummary($window['prev_from'], $window['prev_to'], $share->project_id) : null,
        ];
    }

    /**
     * The automation page: how much of the talking it did, how often it worked, and what it handed to a person.
     *
     * @return array{figures:array<string,int|float|null>,previous:?array<string,int|float|null>}
     */
    private function execAutomation(ReportShare $share, array $window): array
    {
        $at = function (CarbonImmutable $from, CarbonImmutable $to): array {
            $logs = AutomationActionLog::query()->whereBetween('happened_at', [$from, $to]);
            $completed = (clone $logs)->where('result', AutomationActionLog::COMPLETED)->count();
            $failed = (clone $logs)->where('result', AutomationActionLog::FAILED)->count();

            return [
                'coverage' => $this->automation(['from' => $from, 'to' => $to])['handled_pct'],
                'success' => $completed + $failed > 0 ? round($completed / ($completed + $failed) * 100, 1) : null,
                'failures' => $failed,
            ];
        };
        $needsHuman = LeadCounters::apply(Lead::query()->reorder(), 'needs_human')->count();

        return [
            'figures' => $at($window['from'], $window['to']) + ['needs_human' => $needsHuman],
            // What needs a person is a state, not a flow: there is no "last month's" of it to compare.
            'previous' => $share->compare ? $at($window['prev_from'], $window['prev_to']) : null,
        ];
    }

    /**
     * The tracking page: how much of what arrived can be traced, how clean the UTMs are, and whether the
     * sales that were told back to the platforms were accepted.
     *
     * @return array{figures:array<string,int|float|null>,previous:?array<string,int|float|null>}
     */
    private function execTracking(ReportShare $share, array $window): array
    {
        $health = app(TrackingHealth::class)->build(max(1, (int) $window['days']))['summary'];
        $offline = function (CarbonImmutable $from, CarbonImmutable $to): array {
            $rows = ConversionExport::query()->whereBetween('created_at', [$from, $to])->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
            $sent = (int) ($rows[ConversionExport::SENT] ?? 0);
            $failed = (int) ($rows[ConversionExport::FAILED] ?? 0);

            return ['offline_sent' => $sent, 'offline_failed' => $failed, 'offline_success' => $sent + $failed > 0 ? round($sent / ($sent + $failed) * 100, 1) : null];
        };

        return [
            'figures' => [
                'attribution' => $health['unattributed_percent'] !== null ? round(100 - (float) $health['unattributed_percent'], 1) : null,
                'utm_health' => $health['missing_utm_percent'] !== null ? round(100 - (float) $health['missing_utm_percent'], 1) : null,
                'unattributed' => $health['unattributed_percent'],
            ] + $offline($window['from'], $window['to']),
            'previous' => $share->compare ? $offline($window['prev_from'], $window['prev_to']) : null,
        ];
    }

    private function trackingHealth(): array
    {
        return collect(app(ConversionHealth::class)->summary())->map(fn (array $p) => [
            'platform' => $p['platform'], 'state' => $p['state'],
            'sent' => (int) ($p['counts']['sent'] ?? 0), 'failed' => (int) ($p['counts']['failed'] ?? 0),
            'last_sent_at' => $p['last_sent_at'],
        ])->values()->all();
    }

    /**
     * A partner's statement: what they brought down the funnel, the terms they work on, what they are
     * owed and have been paid. Revenue and the value of each deal only if the partner may see revenue;
     * never the company's cost, other partners or the team.
     *
     * @return array<string,mixed>
     */
    private function statement(ReportShare $share, array $window): array
    {
        $partner = $share->partner;
        $steps = LeadFunnel::counts($this->leads($share, $window))['steps'];
        $ledger = (new CommissionLedger)->for([$partner->id])[$partner->id];
        $terms = CommissionLedger::terms($partner);
        $shows = (bool) $partner->show_revenue;

        return [
            'partner' => $partner->name,
            'terms' => ['type' => $terms['type'], 'percent' => $terms['percent'], 'fixed' => $terms['fixed'], 'agreed' => $terms['agreed']],
            'funnel' => ['leads' => $steps['leads'], 'qualified' => $steps['qualified'], 'visits' => $steps['visit'], 'reservations' => $steps['reservation'], 'won' => $steps['won']],
            'commission' => ['due' => $ledger['due'], 'paid' => $ledger['paid'], 'balance' => $ledger['balance']],
            'deals' => array_map(fn (array $d) => ['won_at' => $d['won_at'], 'commission' => $d['commission']] + ($shows ? ['value' => $d['value']] : []), array_slice((new CommissionLedger)->deals($partner), 0, 20)),
            'payments' => $partner->payments()->orderByDesc('paid_on')->orderByDesc('id')->limit(12)->get()->map(fn ($p) => ['paid_on' => $p->paid_on?->toDateString(), 'amount' => round($p->amount_minor / 100, 2), 'reference' => $p->reference])->all(),
        ] + ($shows ? ['revenue' => $ledger['revenue']] : []);
    }

    /**
     * Insights (what is going on) and recommendations (what to do), from the same findings. A public
     * link never carries the deep link into the product.
     *
     * @param  array<string,mixed>  $out
     * @return array<string,mixed>
     */
    private function findings(array $out, ReportShare $share, string $section, array $window, bool $money, string $currency, string $audience): array
    {
        $kind = $section === 'insights' ? 'insight' : 'recommendation';
        $revenue = $this->revenue($share, $window['from'], $window['to']);

        $out[$section] = collect((new Recommendations)->build($window['from'], $window['to'], $share->project_id, $money, $currency, $revenue, $share->partner_id))
            ->where('kind', $kind)->take(6)
            ->map(fn (array $f) => ['key' => $f['key'], 'severity' => $f['severity'], 'values' => $f['values']] + ($audience === 'team' ? ['link' => $f['link']] : []))
            ->values()->all();

        return $out;
    }
}
