<?php

namespace App\Domain\Campaigns;

use App\Domain\Agents\CreativeAgent;
use App\Domain\Analytics\LeadFunnel;
use App\Domain\Leads\LeadClassification;
use App\Enums\LeadStatus;
use App\Models\Campaign;
use App\Models\CampaignSpend;
use App\Models\ConversionExport;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\User;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What each campaign cost and what it brought, side by side.
 *
 * Two sources, never blended into one number without saying so:
 *
 *   platform   spend, impressions, clicks — read from the ad account
 *   CRM        leads, how many were real, engaged, qualified, booked, won, and
 *              what the won ones closed for — read from the leads themselves
 *
 * A campaign's cost per qualified lead is a platform number divided by a CRM
 * number, which is the whole reason this product exists: the platform can only
 * say how many forms were submitted.
 *
 * Spend falls back to what somebody typed in (campaign_spends) for campaigns no
 * ad account has reported on; the row says which it was.
 */
class CampaignMetrics
{
    /** No user means the workspace's own view — used by routines, which act for nobody in particular. */
    public function __construct(private ?User $user, private CarbonInterface $from, private CarbonInterface $to) {}

    /** The first day of the period as the workspace's calendar date, whatever zone the instant was built in. */
    private function dateFrom(): string
    {
        return WorkspaceDay::date($this->from);
    }

    private function dateTo(): string
    {
        return WorkspaceDay::date($this->to);
    }

    /**
     * @param  array{platform?: string, project_id?: int, status?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function rows(array $filters = []): array
    {
        $campaigns = Campaign::query()
            ->with(['project:id,uuid,name', 'account:id,uuid,name'])
            ->whereNull('archived_at')
            ->when($filters['platform'] ?? null, fn ($q, $p) => $q->where('platform', $p))
            ->when($filters['project_id'] ?? null, fn ($q, $id) => $q->where('project_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->get();

        return $this->rowsFor($campaigns);
    }

    /** @return list<array<string, mixed>> */
    private function rowsFor($campaigns): array
    {
        if ($campaigns->isEmpty()) {
            return [];
        }

        $campaigns->loadMissing(['project:id,uuid,name', 'account:id,uuid,name']);
        $platform = $this->platformNumbers();
        $crm = $this->crmNumbers();
        $manual = $this->manualSpend($campaigns);
        $lost = $this->lostReasons();

        return $campaigns->map(function (Campaign $campaign) use ($platform, $crm, $manual, $lost) {
            $p = $platform[$campaign->id] ?? null;
            $c = $crm[$campaign->id] ?? $this->emptyCrm();

            // Where the spend came from and in which currency. Spend is only ever what a platform reported or somebody typed in,
            // for this campaign and this period; it is never worked out from the number of leads or from the budget.
            $spendMinor = $p['spend_minor'] ?? null;
            $spendSource = $spendMinor !== null && $spendMinor > 0 ? 'platform' : null;
            $spendCurrency = $spendSource === 'platform' ? ($p['currency'] ?? null) : null;
            $blocked = $spendSource === 'platform' && ($p['mixed_currency'] ?? false);

            if ($spendSource === null && isset($manual["{$campaign->platform}|{$campaign->name}"])) {
                $m = $manual["{$campaign->platform}|{$campaign->name}"];
                $spendMinor = $m['minor'];
                $spendSource = 'manual';
                $spendCurrency = $m['currency'];
                $blocked = $m['mixed_currency'];
            }

            // Two currencies on one campaign cannot be one number: no spend, and no cost, rather than their sum.
            if ($blocked) {
                $spendMinor = null;
            }

            return array_merge([
                'id' => $campaign->uuid,
                'external_id' => $campaign->external_id,
                'name' => $campaign->name,
                'platform' => $campaign->platform,
                'status' => $campaign->status,
                'origin' => $campaign->origin,
                'objective' => $campaign->objective,
                'project' => $campaign->project ? ['id' => $campaign->project->uuid, 'name' => $campaign->project->name] : null,
                'account' => $campaign->account?->name,
                'daily_budget' => $campaign->daily_budget_minor !== null ? round($campaign->daily_budget_minor / 100, 2) : null,
                // The currency the spend is in (what the platform or the person recorded); the campaign's own when there is none.
                'currency' => $spendCurrency ?? $campaign->currency,
                'spend_blocked' => $blocked ? 'mixed_currency' : null,
                'last_synced_at' => $campaign->last_synced_at?->toIso8601String(),
                'quality_score' => $campaign->quality_score,
                'quality_previous' => $campaign->quality_previous,
                'spend_source' => $spendSource,
                'impressions' => $p['impressions'] ?? null,
                'clicks' => $p['clicks'] ?? null,
                'ctr' => ($p['impressions'] ?? 0) > 0 ? round($p['clicks'] / $p['impressions'] * 100, 2) : null,
                'daily' => $p['daily'] ?? [],
                // Why this campaign's leads were lost: the reasons the reps chose, most common first.
                'lost' => (int) ($lost[$campaign->id] ?? collect())->sum('total'),
                'lost_reasons' => ($lost[$campaign->id] ?? collect())->take(3)
                    ->map(fn ($r) => ['key' => $r->reason, 'label' => $r->label, 'count' => (int) $r->total])->all(),
            ], array_diff_key($c, ['_revenue_minor' => 1, '_won_priced' => 1]), $this->costs($spendMinor, $c));
        })->sortByDesc(fn (array $row) => [$row['spend'] ?? 0, $row['leads']])->values()->all();
    }

    /** @param  list<array<string, mixed>>  $rows */
    public function totals(array $rows): array
    {
        $sum = fn (string $key) => array_sum(array_map(fn ($r) => $r[$key] ?? 0, $rows));
        // The currencies the spend is actually in. A campaign with no currency recorded is counted in the workspace's own;
        // two different stated currencies are never added, whatever their amounts: the spend and every cost made from it
        // are absent (never a sum in no currency), and the per-currency amounts are given so nothing is hidden.
        $spending = collect($rows)->filter(fn ($r) => ($r['spend'] ?? null) !== null);
        $currencies = $spending->pluck('currency')->filter()->unique()->values()->all();
        $mixed = count($currencies) > 1;
        $byCurrency = $spending->filter(fn ($r) => filled($r['currency'] ?? null))->groupBy('currency')->map(fn ($g) => round($g->sum('spend'), 2))->all();

        $spend = $mixed ? 0 : $spending->sum('spend');
        $any = ! $mixed && $spending->isNotEmpty();
        // Costs need money actually spent: a reported zero is a real zero, not a cost of nothing per lead.
        $costable = $any && $spend > 0;
        $leads = $sum('leads');
        $qualified = $sum('qualified');
        $interested = $sum('interested');
        $visits = $sum('visits');
        $reservations = $sum('reservations');
        $opportunities = $sum('opportunities');
        $won = $sum('won');
        $revenue = $sum('revenue');
        $known = fn (string $key) => collect($rows)->contains(fn ($r) => ($r[$key] ?? null) !== null);

        return [
            'campaigns' => count($rows),
            'spend' => $any ? round($spend, 2) : null,
            'leads' => $leads,
            'valid' => $sum('valid'),
            'engaged' => $sum('engaged'),
            'qualified' => $qualified,
            'interested' => $interested,
            'visits' => $visits,
            'reservations' => $reservations,
            'opportunities' => $opportunities,
            'appointments' => $sum('appointments'),
            'won' => $won,
            'revenue' => $known('revenue') ? round($revenue, 2) : null,
            // The sum of the campaigns whose profit is known: a campaign with no spend or no deal value is not counted as zero.
            'profit' => $known('profit') ? round($sum('profit'), 2) : null,
            'won_unpriced' => $sum('won_unpriced'),
            'cpl' => $costable && $leads > 0 ? round($spend / $leads, 2) : null,
            'cpql' => $costable && $qualified > 0 ? round($spend / $qualified, 2) : null,
            'cost_per_interested' => $costable && $interested > 0 ? round($spend / $interested, 2) : null,
            'cost_per_visit' => $costable && $visits > 0 ? round($spend / $visits, 2) : null,
            'cost_per_reservation' => $costable && $reservations > 0 ? round($spend / $reservations, 2) : null,
            'cost_per_opportunity' => $costable && $opportunities > 0 ? round($spend / $opportunities, 2) : null,
            'cpa' => $costable && $won > 0 ? round($spend / $won, 2) : null,
            'cac' => $costable && $won > 0 ? round($spend / $won, 2) : null,
            'roas' => $costable && ($won === 0 || $revenue > 0) ? round($revenue / $spend, 2) : null,
            'qualified_rate' => $leads > 0 ? round($qualified / $leads * 100, 1) : null,
            'won_rate' => $leads > 0 ? round($won / $leads * 100, 1) : null,
            // Different currencies are never added together: a total across them would be a number in no currency at all.
            'mixed_currencies' => $mixed,
            'spend_by_currency' => $mixed ? $byCurrency : null,
        ];
    }

    /**
     * One campaign opened up: its row, its ads with what each cost and brought,
     * the day-by-day spend and leads, and the quality of what arrived.
     *
     * @return array<string, mixed>
     */
    public function detail(Campaign $campaign): array
    {
        $row = collect($this->rowsFor(new Collection([$campaign])))->first();

        $adSpend = MetricSnapshot::query()
            ->where('campaign_id', $campaign->id)
            ->whereNotNull('ad_id')
            ->whereBetween('date', [$this->dateFrom(), $this->dateTo()])
            ->selectRaw('ad_id, sum(spend_minor) as spend, sum(impressions) as impressions, sum(clicks) as clicks')
            ->groupBy('ad_id')
            ->get()
            ->keyBy('ad_id');

        $adCrm = $this->crmQuery()->where('campaign_ref_id', $campaign->id)
            ->whereNotNull('ad_ref_id')
            ->addSelect('ad_ref_id')
            ->groupBy('ad_ref_id')
            ->get()
            ->keyBy('ad_ref_id');

        $creative = app(CreativeAgent::class)->adStats(CarbonImmutable::parse($this->dateTo()), $campaign->id);

        $ads = $campaign->ads()->with(['creative', 'adSet:id,name'])->whereNull('archived_at')->get()
            ->map(function ($ad) use ($adSpend, $adCrm, $creative) {
                $p = $adSpend->get($ad->id);
                $c = $adCrm->get($ad->id);
                $crm = $c ? $this->crmRow($c) : $this->emptyCrm();
                // A campaign whose spend is in two currencies has no spend, and neither do its ads.
                $spend = $p && ! ($row['spend_blocked'] ?? null) ? (int) $p->spend : null;
                $impressions = $p ? (int) $p->impressions : 0;

                return array_merge([
                    'id' => $ad->uuid,
                    'name' => $ad->name,
                    'status' => $ad->status,
                    'ad_set' => $ad->adSet?->name,
                    'fatigue' => isset($creative[$ad->id]) ? CreativeAgent::fatigue($creative[$ad->id]) : null,
                    'impressions' => $p ? $impressions : null,
                    'clicks' => $p ? (int) $p->clicks : null,
                    'ctr' => $impressions > 0 ? round(((int) $p->clicks) / $impressions * 100, 2) : null,
                    'creative' => $ad->creative ? [
                        'format' => $ad->creative->format,
                        'headline' => $ad->creative->headline,
                        'body' => $ad->creative->body,
                        'thumbnail_url' => $ad->creative->thumbnail_url ?? $ad->creative->media_url,
                    ] : null,
                ], array_diff_key($crm, ['_revenue_minor' => 1, '_won_priced' => 1]), $this->costs($spend, $crm));
            })
            ->sortByDesc('qualified')->values()->all();

        $leadsByDay = $this->leads()
            ->where('campaign_ref_id', $campaign->id)
            ->whereBetween('leads.created_at', [WorkspaceDay::startOf($this->dateFrom()), WorkspaceDay::endOf($this->dateTo())])
            ->selectRaw('leads.created_at::date as day, count(*) as total')
            ->groupBy(DB::raw('1'))
            ->pluck('total', 'day');

        $classes = $this->leads()
            ->where('campaign_ref_id', $campaign->id)
            ->whereBetween('leads.created_at', [WorkspaceDay::startOf($this->dateFrom()), WorkspaceDay::endOf($this->dateTo())])
            ->selectRaw(LeadClassification::sql('leads').' as class, count(*) as total')
            ->groupBy(DB::raw('1'))
            ->pluck('total', 'class');

        /*
         * What has been told back to the platform about this campaign's leads —
         * the loop that lets its algorithm learn from customers, not forms.
         */
        $feedback = ConversionExport::query()
            ->whereIn('lead_id', Lead::query()->where('campaign_ref_id', $campaign->id)->select('id'))
            ->selectRaw('event, status, count(*) as total')
            ->groupBy('event', 'status')
            ->get()
            ->groupBy('event')
            ->map(fn ($rows) => $rows->pluck('total', 'status')->map(fn ($n) => (int) $n))
            ->all();

        return [
            'campaign' => $row,
            'feedback' => collect(['qualified', 'appointment', 'won'])->mapWithKeys(fn ($e) => [$e => $feedback[$e] ?? (object) []])->all(),
            'ads' => $ads,
            'leads_daily' => $leadsByDay->map(fn ($n, $day) => ['date' => (string) $day, 'count' => (int) $n])->values()->all(),
            'classification' => collect(LeadClassification::values())->map(fn ($k) => ['key' => $k, 'count' => (int) ($classes[$k] ?? 0)])->all(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function platformNumbers(): array
    {
        $rows = MetricSnapshot::query()
            ->whereBetween('date', [$this->dateFrom(), $this->dateTo()])
            ->selectRaw('campaign_id, date, currency, sum(spend_minor) as spend, sum(impressions) as impressions, sum(clicks) as clicks')
            ->groupBy('campaign_id', 'date', 'currency')
            ->orderBy('date')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $o = &$out[$row->campaign_id];
            $o['spend_minor'] = ($o['spend_minor'] ?? 0) + (int) $row->spend;
            $o['impressions'] = ($o['impressions'] ?? 0) + (int) $row->impressions;
            $o['clicks'] = ($o['clicks'] ?? 0) + (int) $row->clicks;
            $o['daily'][] = ['date' => $row->date->toDateString(), 'spend' => round(((int) $row->spend) / 100, 2)];

            // A row with no currency is read in the campaign's own; two different ones on one campaign make it mixed.
            if (filled($row->currency)) {
                $seen = $o['currencies'] ?? [];
                $seen[$row->currency] = true;
                $o['currencies'] = $seen;
                $o['currency'] = array_key_first($seen);
                $o['mixed_currency'] = count($seen) > 1;
            }
            unset($o);
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function crmNumbers(): array
    {
        $won = LeadStatus::Won->value;
        $invalid = LeadStatus::Invalid->value;
        $replied = "'replied', 'qualified', 'appointment', 'negotiation', '{$won}'";

        $rows = $this->crmQuery()->whereNotNull('campaign_ref_id')
            ->addSelect('campaign_ref_id')
            ->groupBy('campaign_ref_id')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[$row->campaign_ref_id] = $this->crmRow($row);
        }

        return $out;
    }

    /**
     * The reasons leads were lost, per campaign, in the same period and for the same people as the funnel: one grouped query for
     * every campaign. The reason is joined with the lead's own tenant, so an id alone never reaches another workspace's label.
     *
     * @return array<int, \Illuminate\Support\Collection>
     */
    private function lostReasons(): array
    {
        return $this->leads()
            ->whereBetween('leads.created_at', [WorkspaceDay::startOf($this->dateFrom()), WorkspaceDay::endOf($this->dateTo())])
            ->whereNotNull('leads.campaign_ref_id')
            ->where('leads.status', LeadStatus::Lost->value)
            ->leftJoin('lost_reasons', fn ($j) => $j->on('lost_reasons.id', '=', 'leads.lost_reason_id')->on('lost_reasons.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("leads.campaign_ref_id as campaign, coalesce(lost_reasons.key, 'unspecified') as reason, max(lost_reasons.label) as label, count(*) as total")
            ->groupByRaw("leads.campaign_ref_id, coalesce(lost_reasons.key, 'unspecified')")
            ->toBase()->get()
            ->sortByDesc('total')->groupBy('campaign')->all();
    }

    /** The CRM funnel as aggregate columns, for whatever the caller groups by. */
    private function crmQuery()
    {
        $won = LeadStatus::Won->value;
        $invalid = LeadStatus::Invalid->value;
        $replied = "'replied', 'qualified', 'appointment', 'negotiation', '{$won}'";
        $stage = LeadFunnel::stages();

        return $this->leads()
            ->whereBetween('leads.created_at', [WorkspaceDay::startOf($this->dateFrom()), WorkspaceDay::endOf($this->dateTo())])
            ->selectRaw(sprintf(
                "count(*) as leads,
                 count(*) filter (where status <> '%1\$s') as valid,
                 count(*) filter (where first_response_at is not null or status in (%2\$s)) as engaged,
                 count(*) filter (where %5\$s) as qualified,
                 count(*) filter (where %6\$s) as interested,
                 count(*) filter (where %7\$s) as visits,
                 count(*) filter (where %8\$s) as reservations,
                 count(*) filter (where %9\$s) as appointments,
                 count(*) filter (where %10\$s) as opportunities,
                 count(*) filter (where status = '%3\$s') as won,
                 count(*) filter (where (%4\$s) in ('cold', 'new')) as cold,
                 count(*) filter (where (%4\$s) in ('hot', 'priority')) as hot,
                 %11\$s",
                $invalid, $replied, $won, LeadClassification::sql('leads'),
                $stage['qualified'], $stage['interested'], $stage['visit'], $stage['reservation'], $stage['booked'], $stage['opportunity'],
                DealRevenue::select(),
            ));
    }

    private function crmRow(object $row): array
    {
        return [
            'leads' => (int) $row->leads,
            'valid' => (int) $row->valid,
            'engaged' => (int) $row->engaged,
            'qualified' => (int) $row->qualified,
            'interested' => (int) $row->interested,
            'visits' => (int) $row->visits,
            'reservations' => (int) $row->reservations,
            'appointments' => (int) $row->appointments,
            'opportunities' => (int) $row->opportunities,
            'won' => (int) $row->won,
            'cold' => (int) $row->cold,
            'hot' => (int) $row->hot,
            'revenue' => round(((int) $row->revenue_minor) / 100, 2),
            '_revenue_minor' => (int) $row->revenue_minor,
            '_won_priced' => (int) $row->won_priced,
        ];
    }

    private function leads()
    {
        $query = Lead::query();

        return ($this->user ? $query->visibleTo($this->user) : $query)->reorder();
    }

    private function emptyCrm(): array
    {
        return ['leads' => 0, 'valid' => 0, 'engaged' => 0, 'qualified' => 0, 'interested' => 0, 'visits' => 0, 'reservations' => 0, 'appointments' => 0, 'opportunities' => 0, 'won' => 0, 'cold' => 0, 'hot' => 0, 'revenue' => 0.0, '_revenue_minor' => 0, '_won_priced' => 0];
    }

    /** @return array<string, array{minor:int, currency:?string, mixed_currency:bool}> keyed "platform|name" */
    private function manualSpend($campaigns): array
    {
        return CampaignSpend::query()
            ->whereBetween('spend_date', [$this->dateFrom(), $this->dateTo()])
            ->whereIn('campaign_name', $campaigns->pluck('name')->unique()->all())
            ->selectRaw('platform, campaign_name, currency, sum(amount_minor) as total')
            ->groupBy('platform', 'campaign_name', 'currency')
            ->get()
            ->groupBy(fn ($row) => "{$row->platform}|{$row->campaign_name}")
            ->map(fn ($rows) => [
                'minor' => (int) $rows->sum('total'),
                'currency' => $rows->count() === 1 ? ($rows->first()->currency ?: null) : null,
                'mixed_currency' => $rows->pluck('currency')->filter()->unique()->count() > 1,
            ])
            ->all();
    }

    /**
     * Null rather than zero whenever a number cannot be computed: a campaign
     * nobody costed is not free, and one whose sales nobody valued does not
     * return nothing.
     *
     * @return array<string, mixed>
     */
    private function costs(?int $spendMinor, array $crm): array
    {
        // A cost needs money actually spent: a reported zero is a real zero spend, not a cost of nothing per lead.
        $per = fn (int $divisor) => $spendMinor !== null && $spendMinor > 0 && $divisor > 0 ? round($spendMinor / $divisor / 100, 2) : null;
        $share = fn (int $part) => $crm['leads'] > 0 ? round($part / $crm['leads'] * 100, 1) : null;

        $deals = DealRevenue::figures($crm['leads'], $crm['won'], $crm['_won_priced'], $crm['_revenue_minor'], $spendMinor);

        return [
            'spend' => $spendMinor !== null ? round($spendMinor / 100, 2) : null,
            // The recorded deal values of the won leads, absent when those leads carry none; profit is revenue minus this spend.
            'revenue' => $deals['revenue'],
            'profit' => $deals['profit'],
            'won_unpriced' => $deals['won_unpriced'],
            'cpl' => $per($crm['leads']),
            // Null, not the whole spend, when nothing qualified: the cost of
            // nothing is the finding itself, and the leads column says so.
            'cpql' => $per($crm['qualified']),
            'cost_per_appointment' => $per($crm['appointments']),
            // What one opportunity (qualified or past it, not lost) cost: null without real spend, never the whole spend.
            'cost_per_opportunity' => $per($crm['opportunities']),
            // What it cost to get one person to each step the business cares about.
            'cost_per_interested' => $per($crm['interested']),
            'cost_per_visit' => $per($crm['visits']),
            'cost_per_reservation' => $per($crm['reservations']),
            'cpa' => $per($crm['won']),
            // Customer acquisition cost: the same division as cost per won, named for the question it answers.
            'cac' => $per($crm['won']),
            'roas' => $spendMinor !== null && $spendMinor > 0 && ($crm['won'] === 0 || $crm['_revenue_minor'] > 0)
                ? round($crm['_revenue_minor'] / $spendMinor, 2)
                : null,
            'revenue_per_lead' => $crm['leads'] > 0 && $crm['_revenue_minor'] > 0 ? round($crm['_revenue_minor'] / $crm['leads'] / 100, 2) : null,
            'qualified_rate' => $share($crm['qualified']),
            'won_rate' => $share($crm['won']),
            'cold_rate' => $share($crm['cold']),
        ];
    }
}
