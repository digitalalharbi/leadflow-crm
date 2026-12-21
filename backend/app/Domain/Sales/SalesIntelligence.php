<?php

namespace App\Domain\Sales;

use App\Domain\Analytics\LeadFunnel;
use App\Domain\Automation\AutomationCentre;
use App\Domain\Leads\LeadCounters;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The sales-intelligence figures, computed ONE way.
 *
 * Analytics, the live report, a saved report (a frozen copy of the live one) and the e-mailed summaries all read
 * these methods, so a figure cannot mean one thing on one screen and another on the next. Every method takes leads
 * that the caller has already scoped (`SalesFilters`), which keeps the filters (period, project, workspace, source,
 * owner) in one place and the tenant scope on every query.
 *
 * DEFINITIONS
 *   leads                  arrived in the period.
 *   qualified              reached "qualified" or beyond (the funnel's cohort measure, not LeadCounters' current state).
 *   opportunity            reached "interested" or beyond.
 *   qualification_rate     qualified / leads, percent.
 *   conversion_rate        won / leads, percent.
 *   quality                average score of the leads that have been scored (score > 0); a lead never scored is no evidence.
 *   response_minutes       median minutes from arrival to first contact, over leads that were contacted. Imported
 *                          history is excluded: it "arrived" today and was contacted months ago.
 *   cycle_days             median days from arrival to won, over won leads. Imported history excluded.
 *   cpl                    spend / leads. cost_per_opportunity: spend / opportunities. Only where spend really exists
 *                          (more than zero) and the viewer may see money; a figure that cannot be known is null.
 *   revenue, avg_deal      the value of won deals, only where the viewer may see revenue.
 *
 * Absent data is null (a dash on the page), never zero and never a fall. Money the viewer may not see is not in the
 * result at all.
 *
 * AUTOMATION SHARE keeps three different things apart and never adds them: `leads` (people), `events` (what
 * automation did, one per action) and `tasks` (follow-ups waiting on a person).
 */
final class SalesIntelligence
{
    /** Figures that are spend divided by something. */
    public const COST_KEYS = ['cpl', 'cost_per_opportunity'];

    /** Figures that are the value of deals. */
    public const REVENUE_KEYS = ['revenue', 'avg_deal'];

    /** Every figure a sales-intelligence component can carry. */
    public const FIGURES = ['leads', 'qualified', 'opportunities', 'won', 'quality', 'qualification_rate', 'conversion_rate', 'response_minutes', 'cycle_days', 'cpl', 'cost_per_opportunity', 'revenue', 'avg_deal'];

    /** The dimensions a breakdown can be cut by. */
    public const DIMENSIONS = ['platform', 'campaign', 'rep'];

    /**
     * The headline figures of a set of leads.
     *
     * @param  Builder<Lead>  $cohort  already scoped
     * @param  float|null  $spend  what the ads cost for these leads, null when nobody recorded it
     * @return array<string,int|float|null>
     */
    public static function figures(Builder $cohort, ?float $spend, bool $costs, bool $earnings): array
    {
        $row = self::aggregate($cohort)->first();

        return self::shape($row, $spend, $costs, $earnings);
    }

    /**
     * The same figures cut by source, campaign or person: each row the same shape as the headline, so the rows add
     * up to it. Spend is looked up per row where the ad account has it; a row it cannot be matched to has no cost.
     *
     * @param  Builder<Lead>  $cohort
     * @param  array<string,float|null>  $spendBy  platform => spend, or "platform|campaign" => spend
     * @return list<array<string,mixed>>
     */
    public static function breakdown(Builder $cohort, string $by, array $spendBy, bool $costs, bool $earnings, int $limit = 10): array
    {
        $group = match ($by) {
            'platform' => ['leads.platform'],
            'campaign' => ['leads.platform', 'leads.campaign_name'],
            'rep' => ['leads.assigned_to'],
            default => throw new \InvalidArgumentException("Unknown dimension {$by}"),
        };

        $rows = self::aggregate($cohort)->selectRaw(implode(', ', array_map(fn (string $c) => "{$c} as ".str_replace('leads.', 'g_', $c), $group)))
            ->groupBy($group)->orderByDesc('leads')->limit(max(1, $limit))->get();

        $names = $by === 'rep'
            // Users are not tenant-scoped by the model: the workspace is named, whatever the ids say.
            ? User::query()->where('tenant_id', app(TenantContext::class)->id())->whereIn('id', $rows->pluck('g_assigned_to')->filter()->all())->pluck('name', 'id')
            : collect();

        return $rows->map(function ($row) use ($by, $spendBy, $costs, $earnings, $names) {
            $key = match ($by) {
                'platform' => $row->g_platform,
                'campaign' => $row->g_campaign_name,
                'rep' => $row->g_assigned_to,
            };
            $spend = match ($by) {
                'platform' => $spendBy[$row->g_platform ?? ''] ?? null,
                'campaign' => $spendBy[($row->g_platform ?? '').'|'.($row->g_campaign_name ?? '')] ?? null,
                default => null,
            };

            return [
                'key' => $key === null ? null : (string) $key,
                'label' => $by === 'rep' ? ($key === null ? null : ($names[$key] ?? null)) : ($key === null ? null : (string) $key),
            ] + ($by === 'campaign' ? ['platform' => $row->g_platform] : [])
                + self::shape($row, $spend, $costs, $earnings);
        })->all();
    }

    /**
     * Why leads were lost, from the reason the rep chose: the period's lost leads, grouped, with each reason's share.
     *
     * @param  Builder<Lead>  $cohort
     * @return array{total:int,rows:list<array{key:string,label:?string,count:int,share:?float}>}
     */
    public static function lossReasons(Builder $cohort, int $limit = 8): array
    {
        $rows = (clone $cohort)->reorder()->where('leads.status', 'lost')
            // The reason must be the lead's own workspace's: the join carries the tenant, never trusting the id alone.
            ->leftJoin('lost_reasons', fn ($j) => $j->on('lost_reasons.id', '=', 'leads.lost_reason_id')->on('lost_reasons.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("coalesce(lost_reasons.key, 'unspecified') as reason, max(lost_reasons.label) as label, count(*) as total")
            ->groupBy(DB::raw("coalesce(lost_reasons.key, 'unspecified')"))->orderByDesc('total')->toBase()->get();

        $total = (int) $rows->sum('total');

        return [
            'total' => $total,
            'rows' => $rows->take(max(1, $limit))->map(fn ($r) => [
                'key' => (string) $r->reason, 'label' => $r->label, 'count' => (int) $r->total, 'share' => LeadCounters::rate((int) $r->total, $total),
            ])->values()->all(),
        ];
    }

    /**
     * How much of the work the automation did, and how often a person had to take over.
     *
     * `events` are actions: what automation carried out against what people did (calls, messages, notes). Their ratio
     * is the share. `leads` are people: of the leads automation worked on, how many it handed to a person. `tasks` are
     * follow-ups waiting on somebody. The three are reported side by side and never summed.
     *
     * Time saved is an ESTIMATE: the actions automation carried out, each weighted by the minutes a person would have
     * spent (`platform.manual_action_minutes`, returned as `assumption`). With nothing carried out there is no figure.
     *
     * @return array<string,mixed>
     */
    public static function automationShare(SalesFilters $filters): array
    {
        $weights = (array) config('platform.manual_action_minutes');
        $ids = fn () => $filters->scope()->select('leads.id');

        $logs = fn () => AutomationActionLog::query()->whereBetween('happened_at', [$filters->from, $filters->to])
            ->when($filters->narrowed(), fn ($q) => $q->whereIn('lead_id', $ids()));

        $automated = (clone $logs())->where('mode', AutomationRule::MODE_AUTO)->where('result', AutomationActionLog::COMPLETED)->count();
        $failed = $logs()->where('result', AutomationActionLog::FAILED)->count();
        $waiting = $logs()->where('result', AutomationActionLog::NEEDS_HUMAN)->count();

        $human = LeadActivity::query()->whereBetween('created_at', [$filters->from, $filters->to])
            ->whereNotNull('user_id')->whereIn('type', AutomationCentre::humanTypes())
            ->when($filters->narrowed(), fn ($q) => $q->whereIn('lead_id', $ids()))->count();

        $done = $logs()->where('mode', AutomationRule::MODE_AUTO)->whereIn('result', [AutomationActionLog::COMPLETED, AutomationActionLog::RECOVERED])
            ->whereIn('action_type', array_keys($weights))->toBase()->selectRaw('action_type, count(*) as total')->groupBy('action_type')->orderBy('action_type')->pluck('total', 'action_type');
        $actions = (int) $done->sum();

        $cohort = $filters->cohort();
        $reached = "leads.automation_state is not null and not (leads.automation_state = 'handed_off' and leads.needs_human_reason = 'unreached')";
        $handed = "leads.automation_state = 'handed_off' and leads.needs_human_reason is distinct from 'unreached'";
        $row = (clone $cohort)->reorder()->selectRaw("count(*) filter (where {$reached}) as worked, count(*) filter (where {$handed}) as handed")->first();

        $open = FollowUp::query()->pending()->when($filters->narrowed(), fn ($q) => $q->whereIn('lead_id', $ids()));

        return [
            'share' => LeadCounters::rate($automated, $automated + $human),
            'events' => ['automated' => $automated, 'human' => $human, 'failed' => $failed, 'waiting_for_person' => $waiting],
            'leads' => ['worked' => (int) $row->worked, 'handed_to_person' => (int) $row->handed],
            'tasks' => ['open' => (clone $open)->count(), 'overdue' => (clone $open)->where('due_at', '<', now())->count()],
            'takeover_rate' => LeadCounters::rate((int) $row->handed, (int) $row->worked),
            'estimated_minutes' => $actions > 0 ? (int) $done->map(fn ($n, $type) => $n * $weights[$type])->sum() : null,
            'estimated_actions' => $actions,
            'estimate' => true,
            'assumption' => $done->keys()->mapWithKeys(fn (string $type) => [$type => (int) $weights[$type]])->all(),
        ];
    }

    /**
     * What the ads cost, as the per-source and per-campaign tables need it, from a CampaignRevenue result.
     * A figure of zero or less is "nobody recorded it", not "it was free".
     *
     * @param  array<string,mixed>  $engine
     * @return array{total:?float,platform:array<string,?float>,campaign:array<string,?float>}
     */
    public static function spendMaps(array $engine, array $platforms = []): array
    {
        $positive = fn ($v) => $v !== null && (float) $v > 0 ? (float) $v : null;

        $byPlatform = [];
        foreach ($engine['mix']['platforms'] ?? [] as $p) {
            $byPlatform[(string) $p['key']] = $positive($p['spend'] ?? null);
        }

        $byCampaign = [];
        foreach ($engine['campaigns'] ?? [] as $c) {
            $byCampaign[($c['platform'] ?? '').'|'.($c['name'] ?? '')] = $positive($c['spend'] ?? null);
        }

        $total = $platforms === []
            ? $positive($engine['totals']['spend'] ?? null)
            : (($known = array_filter(array_intersect_key($byPlatform, array_flip($platforms)), fn ($v) => $v !== null)) === [] ? null : (float) array_sum($known));

        return ['total' => $total, 'platform' => $byPlatform, 'campaign' => $byCampaign];
    }

    /** Just the money fields a viewer may not have, removed from a row or a headline. @param array<string,mixed> $row @return array<string,mixed> */
    public static function withhold(array $row, bool $costs, bool $earnings): array
    {
        return array_diff_key($row, array_flip(array_merge($costs ? [] : self::COST_KEYS, $earnings ? [] : self::REVENUE_KEYS)));
    }

    /** One SQL pass over the leads. @param Builder<Lead> $cohort */
    private static function aggregate(Builder $cohort): Builder
    {
        $stage = LeadFunnel::stages();
        $live = LeadCounters::liveSql();

        return (clone $cohort)->reorder()->selectRaw("
            count(*) as leads,
            count(*) filter (where {$stage['qualified']}) as qualified,
            count(*) filter (where {$stage['interested']}) as opportunities,
            count(*) filter (where {$stage['won']}) as won,
            round(avg(leads.score) filter (where leads.score > 0)) as quality,
            percentile_cont(0.5) within group (order by extract(epoch from (leads.first_contact_at - leads.created_at)) / 60)
                filter (where {$live} and leads.first_contact_at is not null and leads.first_contact_at >= leads.created_at) as response_minutes,
            percentile_cont(0.5) within group (order by extract(epoch from (leads.won_at - leads.created_at)) / 86400)
                filter (where {$live} and {$stage['won']} and leads.won_at is not null and leads.won_at >= leads.created_at) as cycle_days,
            coalesce(sum(leads.deal_value_minor) filter (where {$stage['won']}), 0) as revenue_minor,
            count(*) filter (where {$stage['won']} and leads.deal_value_minor is not null) as priced_won");
    }

    /** @return array<string,int|float|null> */
    private static function shape(object $row, ?float $spend, bool $costs, bool $earnings): array
    {
        $leads = (int) $row->leads;
        $opportunities = (int) $row->opportunities;
        $known = $costs && $spend !== null && $spend > 0;

        $figures = [
            'leads' => $leads,
            'qualified' => (int) $row->qualified,
            'opportunities' => $opportunities,
            'won' => (int) $row->won,
            'quality' => $row->quality === null ? null : (int) $row->quality,
            'qualification_rate' => LeadCounters::rate((int) $row->qualified, $leads),
            'conversion_rate' => LeadCounters::rate((int) $row->won, $leads),
            'response_minutes' => $row->response_minutes === null ? null : (int) round((float) $row->response_minutes),
            'cycle_days' => $row->cycle_days === null ? null : round((float) $row->cycle_days, 1),
        ];

        if ($costs) {
            $figures['cpl'] = $known && $leads > 0 ? round($spend / $leads, 2) : null;
            $figures['cost_per_opportunity'] = $known && $opportunities > 0 ? round($spend / $opportunities, 2) : null;
        }

        if ($earnings) {
            $figures['revenue'] = (int) $row->priced_won > 0 ? round(((int) $row->revenue_minor) / 100, 2) : null;
            $figures['avg_deal'] = (int) $row->priced_won > 0 ? round(((int) $row->revenue_minor) / 100 / (int) $row->priced_won, 2) : null;
        }

        return $figures;
    }
}
