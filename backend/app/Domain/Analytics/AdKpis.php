<?php

namespace App\Domain\Analytics;

use App\Domain\Campaigns\AdMetricAvailability;
use App\Domain\Tracking\PlatformCapabilities;
use App\Models\Ad;
use App\Models\AdSet;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\User;
use App\Support\WorkspaceDay;
use Illuminate\Support\Facades\DB;

/**
 * The ad figures of `KpiRegistry` (kind `ad`), computed once: spend, impressions, clicks, CTR, CPC, CPM, the platform's own
 * lead claim, our received leads, qualified (the funnel's one rule), CPL and cost per qualified.
 *
 * Rules (spec 7.2): a figure with no denominator or no data is `value: null` with a `reason`, never zero; two currencies are
 * never added; a snapshot is read at the level asked and levels are never mixed; reach and frequency are not stored, so they are
 * `not_provided` and, by rule, never summed across platforms (a person seen on two platforms is one person).
 * The platform's claim (`platform_leads`) sits beside, and apart from, the leads we received.
 */
final class AdKpis
{
    public const KEYS = ['spend', 'impressions', 'clicks', 'ctr', 'cpc', 'cpm', 'platform_leads', 'leads', 'contacted', 'qualified', 'opportunities', 'visits', 'reservations', 'won', 'lost', 'not_reached', 'qualified_rate', 'cpl', 'cost_per_qualified', 'cost_per_opportunity', 'cost_per_won', 'reach', 'frequency', 'video_views', 'video_completion'];

    private const LEVEL = ['campaign' => ['campaign_id', 'campaign_ref_id', Campaign::class], 'ad_set' => ['ad_set_id', 'ad_set_ref_id', AdSet::class], 'ad' => ['ad_id', 'ad_ref_id', Ad::class]];

    /**
     * @return list<array<string,mixed>> one row per entity of the level that has spend rows or leads in the period
     */
    public static function rows(User $user, string $level, string $from, string $to, ?string $platform = null, bool $breakdown = false): array
    {
        abort_unless(isset(self::LEVEL[$level]), 422);
        [$snapCol, $leadCol, $model] = self::LEVEL[$level];

        // Entities the person may see (campaign project scope applies to every level through the campaign).
        $visible = $model::query()->when($level !== 'campaign', fn ($q) => $q->whereIn('campaign_id', Campaign::query()->select('id')))->get()->keyBy('id');

        $snaps = MetricSnapshot::query()->where('level', $level)->whereBetween('date', [$from, $to])
            ->whereIn($snapCol, $visible->keys())
            ->when($platform, fn ($q) => $q->where('platform', $platform))
            ->selectRaw("{$snapCol} as ref, platform, coalesce(currency, '') as currency, sum(spend_minor) as spend, sum(impressions) as impressions, sum(clicks) as clicks, sum(leads) as platform_leads")
            ->groupBy($snapCol, 'platform', 'currency')->toBase()->get()->groupBy('ref');

        $scope = fn () => Lead::query()->visibleTo($user)->reorder()->whereIn("leads.{$leadCol}", $visible->keys())
            ->where('leads.created_at', '>=', WorkspaceDay::startOf((string) $from))->where('leads.created_at', '<=', WorkspaceDay::endOf((string) $to));
        $crm = $scope()
            // One counting rule for every step: the funnel's own (LeadFunnel), so an ad's numbers equal the lists the funnel opens.
            ->selectRaw("leads.{$leadCol} as ref, ".LeadFunnel::aggregateSelect(['leads', 'contacted', 'qualified', 'visits', 'reservations', 'won', 'lost']).', count(*) filter (where leads.first_attempt_at is not null and leads.first_reached_at is null) as not_reached, count(*) filter (where '.LeadFunnel::stages()['opportunity'].') as opportunities')
            ->groupBy("leads.{$leadCol}")->toBase()->get()->keyBy('ref');

        $why = $breakdown ? self::breakdown($scope, $leadCol) : [];
        $out = [];

        foreach ($visible as $id => $entity) {
            $s = $snaps->get($id);
            $c = $crm->get($id);

            if ($s === null && $c === null) {
                continue;
            }

            $out[] = ['id' => $entity->uuid, 'external_id' => $entity->external_id, 'name' => $entity->name, 'level' => $level, 'kpis' => self::compute($s?->all(), $c), 'lists' => self::lists($level, $entity->uuid, $from, $to)] + ($breakdown ? ['breakdown' => $why[$id] ?? ['lost_reasons' => [], 'last_outcomes' => []]] : []);
        }

        return $out;
    }

    /**
     * Why an ad's leads were lost and how their last call ended: a split of the SAME leads the row counts, not a new number.
     * The reasons add up to `lost` (the funnel's rule); an old lost lead with no reason reads `unspecified`, never dropped.
     * `last_outcomes` counts only leads that have a call with an outcome; the rest are simply absent, not "none".
     *
     * @return array<int,array{lost_reasons:list<array<string,mixed>>,last_outcomes:list<array<string,mixed>>}> by entity id
     */
    private static function breakdown(\Closure $scope, string $leadCol): array
    {
        $lost = $scope()->where('leads.status', 'lost')
            ->leftJoin('lost_reasons as lr', fn ($j) => $j->on('lr.id', '=', 'leads.lost_reason_id')->on('lr.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("leads.{$leadCol} as ref, lr.key as reason_key, coalesce(lr.label, '') as label, count(*) as n")
            ->groupBy("leads.{$leadCol}", 'lr.key', 'lr.label')->orderByDesc('n')->toBase()->get();

        $last = $scope()
            ->joinSub(
                DB::table('calls')->whereNotNull('outcome')
                    ->selectRaw('distinct on (tenant_id, lead_id) tenant_id, lead_id, outcome')->orderBy('tenant_id')->orderBy('lead_id')->orderByDesc('started_at'),
                'lc', fn ($j) => $j->on('lc.lead_id', '=', 'leads.id')->on('lc.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("leads.{$leadCol} as ref, lc.outcome as outcome, count(*) as n")
            ->groupBy("leads.{$leadCol}", 'lc.outcome')->orderByDesc('n')->toBase()->get();

        $out = [];
        foreach ($lost as $r) {
            $out[$r->ref]['lost_reasons'][] = ['key' => $r->reason_key ?: 'unspecified', 'label' => $r->label ?: null, 'count' => (int) $r->n];
        }
        foreach ($last as $r) {
            $out[$r->ref]['last_outcomes'][] = ['outcome' => $r->outcome, 'count' => (int) $r->n];
        }

        return array_map(fn ($b) => ['lost_reasons' => $b['lost_reasons'] ?? [], 'last_outcomes' => $b['last_outcomes'] ?? []], $out);
    }

    /**
     * @param  list<object>|null  $snapshotGroups  rows of one entity grouped by platform and currency
     * @return array<string,array{value:int|float|null,reason:?string,currency?:?string}>
     */
    public static function compute(?array $snapshotGroups, ?object $crm): array
    {
        $currencies = $snapshotGroups ? array_values(array_unique(array_map(fn ($r) => $r->currency, $snapshotGroups))) : [];
        $mixed = count($currencies) > 1;
        $has = $snapshotGroups !== null;
        $sum = fn (string $k) => $has ? (int) array_sum(array_map(fn ($r) => (int) $r->{$k}, $snapshotGroups)) : null;

        $spend = $sum('spend');
        $impr = $sum('impressions');
        $clicks = $sum('clicks');
        $plat = $sum('platform_leads');
        $leads = $crm ? (int) $crm->leads : 0;
        $qual = $crm && isset($crm->qualified) ? (int) $crm->qualified : 0;
        $opp = $crm && isset($crm->opportunities) ? (int) $crm->opportunities : 0;
        $won = $crm && isset($crm->won) ? (int) $crm->won : 0;
        // A step has a number only where leads arrived; with none, it is a dash and not a zero.
        $step = fn (string $k) => $crm && $leads > 0 && isset($crm->{$k}) ? ['value' => (int) $crm->{$k}, 'reason' => null] : self::none('no_leads');

        $money = fn (?int $minor, string $reasonIfNone = 'no_spend_data') => $minor === null ? self::none($reasonIfNone) : ($mixed ? self::none('mixed_currency') : ['value' => round($minor / 100, 2), 'reason' => null, 'currency' => $currencies[0] ?: null]);
        $ratio = function (?int $num, ?int $den, float $scale, int $dp, bool $isMoney) use ($mixed) {
            if ($num === null || $den === null) {
                return self::none('no_spend_data');
            }
            if ($den === 0) {
                return self::none('zero_denominator');
            }
            if ($isMoney && $mixed) {
                return self::none('mixed_currency');
            }

            return ['value' => round($num / $den * $scale, $dp), 'reason' => null];
        };

        return [
            'spend' => $money($spend),
            'impressions' => $impr === null ? self::none('no_spend_data') : ['value' => $impr, 'reason' => null],
            'clicks' => $clicks === null ? self::none('no_spend_data') : ['value' => $clicks, 'reason' => null],
            'ctr' => $ratio($clicks, $impr, 100, 2, false),
            'cpc' => $ratio($spend, $clicks, 0.01, 2, true),
            'cpm' => $ratio($spend, $impr, 10, 2, true),
            'platform_leads' => $plat === null ? self::none('no_spend_data') : ['value' => $plat, 'reason' => null],
            'leads' => ['value' => $leads, 'reason' => null],
            'contacted' => $step('contacted'),
            'qualified' => ['value' => $qual, 'reason' => null],
            'opportunities' => $step('opportunities'),
            'visits' => $step('visits'),
            'reservations' => $step('reservations'),
            'won' => $step('won'),
            'lost' => $step('lost'),
            // A person tried and never reached them: the ad brought a lead that could not be spoken to.
            'not_reached' => $step('not_reached'),
            // Quality from the ad's own base: qualified out of the leads it brought, never out of clicks or spend.
            'qualified_rate' => $leads > 0 ? ['value' => round($qual / $leads * 100, 1), 'reason' => null] : self::none('no_leads'),
            'cpl' => $ratio($spend, $leads, 0.01, 2, true),
            'cost_per_qualified' => $ratio($spend, $qual, 0.01, 2, true),
            // Not stored today: `available_not_stored` where the platform documents the metric, `not_provided` where it does not.
            'reach' => self::none(self::unstored($snapshotGroups, 'reach')),
            'frequency' => self::none(self::unstored($snapshotGroups, 'frequency')),
            'video_views' => self::none(self::unstored($snapshotGroups, 'video_views')),
            'video_completion' => self::none(self::unstored($snapshotGroups, 'video_completion')),
            'cost_per_opportunity' => $ratio($spend, $opp, 0.01, 2, true),
            'cost_per_won' => $ratio($spend, $won, 0.01, 2, true),
        ];
    }

    /**
     * The lists behind the two figures that are leads of ours (`leads`, `qualified`): the entity's leads for the same dates, by the same
     * filters the count was made with. The platform's own figures (spend, clicks, reach and so on) are not leads and have no list.
     *
     * @return array{leads:string,qualified:string}
     */
    private static function lists(string $level, string $uuid, string $from, string $to): array
    {
        $param = ['campaign' => 'campaign_ref', 'ad_set' => 'ad_set_ref', 'ad' => 'ad_ref'][$level];
        $base = [$param => [$uuid], 'date_from' => $from, 'date_to' => $to];

        return [
            'leads' => '/leads?'.http_build_query($base, '', '&', PHP_QUERY_RFC3986),
            'qualified' => '/leads?'.http_build_query($base + ['funnel' => 'qualified'], '', '&', PHP_QUERY_RFC3986),
        ];
    }

    /** @param list<object>|null $groups */
    private static function unstored(?array $groups, string $metric): string
    {
        $platforms = $groups ? array_unique(array_map(fn ($r) => PlatformCapabilities::sourceOf($r->platform) ?? $r->platform, $groups)) : [];

        foreach ($platforms as $p) {
            if (AdMetricAvailability::for($p)[$metric]['state'] === 'available_not_stored') {
                return 'available_not_stored';
            }
        }

        return 'not_provided';
    }

    private static function none(string $reason): array
    {
        return ['value' => null, 'reason' => $reason];
    }
}
