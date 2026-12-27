<?php

namespace App\Domain\Campaigns;

use App\Domain\Agents\CreativeAgent;
use App\Domain\Analytics\LeadFunnel;
use App\Domain\Analytics\SourceAttribution;
use App\Domain\Tracking\LeadOrigins;
use App\Domain\Tracking\PlatformCapabilities;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\User;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the ad data says to look at, computed on the server so a screen, a digest and an alert read one answer:
 *
 *   unqualified_sources  sources whose qualified share is under half of the workspace's own (never a fixed number),
 *                        judged only from 10 leads (the screen's own rule), each with the list its number opens
 *   content              one creative used by several ads, read together by its platform id: leads, qualified and the
 *                        click-through fall (CreativeAgent::fatigue) over all of its ads; a dash when there is too little to say
 *   origin_split         attributed / direct / unknown. Direct (organic, a visit, our own page) is how people arrive;
 *                        unknown (a paid lead that carried nothing, a chat or an import) is a gap in what we can know. Never merged.
 *
 * Correlation is reported, not blamed: nothing here says why.
 */
final class AdDiscovery
{
    public const MIN_LEADS = 10;

    /** The workspace's own calendar day of a moment: at 00:30 in Riyadh it is already tomorrow there, and still yesterday in UTC. */
    private static function day(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(WorkspaceDay::zone())->toDateString();
    }

    /** @return array{unqualified_sources:list<array<string,mixed>>,content:list<array<string,mixed>>,origin_split:array<string,mixed>} */
    public static function build(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        return [
            'unqualified_sources' => self::unqualifiedSources($user, $from, $to),
            'content' => self::content($user),
            'origin_split' => self::originSplit($user, $from, $to),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function unqualifiedSources(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = SourceAttribution::between($user, $from, $to)['rows'];
        $leads = array_sum(array_column($rows, 'leads'));
        $qualified = array_sum(array_column($rows, 'qualified'));
        $base = $leads > 0 ? $qualified / $leads : null;
        $query = http_build_query(['date_from' => self::day($from), 'date_to' => self::day($to)]);

        return array_values(array_map(fn (array $r) => [
            'source' => $r['source'],
            'family' => $r['family'],
            'leads' => $r['leads'],
            'qualified' => $r['qualified'],
            'qualified_share' => $r['leads'] > 0 ? round($r['qualified'] / $r['leads'] * 100, 1) : null,
            'workspace_share' => $base !== null ? round($base * 100, 1) : null,
            'lost' => $r['lost'],
            'lost_reasons' => $r['lost_reasons'],
            'href' => '/leads?'.$query.'&'.http_build_query(['hier' => ['source' => $r['family']]]),
        ], array_filter($rows, fn (array $r) => $base !== null && $r['leads'] >= self::MIN_LEADS && $base / 2 > $r['qualified'] / $r['leads'])));
    }

    /**
     * Content compared by what is stored about it: its format, its call to action and how long its text is. A value is read
     * from the creatives table only (no video length, placement or landing page is stored, so none is compared), over the leads
     * that came through its ads in the period; the rate is a dash when no lead came. Each row opens the list it counts.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public static function contentTraits(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        $ads = Ad::query()->whereNull('archived_at')->whereNotNull('creative_id')->whereIn('campaign_id', Campaign::query()->select('id'))
            ->with('creative:id,format,call_to_action,headline,body')->get(['id', 'creative_id']);
        $query = http_build_query(['date_from' => self::day($from), 'date_to' => self::day($to)]);
        $valueOf = [
            'format' => fn ($c) => $c->format ?: null,
            'cta' => fn ($c) => $c->call_to_action ?: null,
            'length' => function ($c) {
                $n = mb_strlen((string) $c->headline.(string) $c->body);
                foreach (AdHierarchy::LENGTH as $k => [$lo, $hi]) {
                    if ($n >= $lo && $n <= $hi) {
                        return $k;
                    }
                }

                return null;
            },
        ];

        $out = [];
        foreach (AdHierarchy::TRAITS as $trait) {
            $groups = $ads->filter(fn ($ad) => $ad->creative && $valueOf[$trait]($ad->creative) !== null)->groupBy(fn ($ad) => $valueOf[$trait]($ad->creative));
            $out[$trait] = $groups->map(function ($group, $value) use ($user, $from, $to, $trait, $query) {
                $row = AdHierarchy::applyTrait(Lead::query()->visibleTo($user)->reorder(), $trait, (string) $value)
                    ->where('leads.created_at', '>=', WorkspaceDay::startOf(self::day($from)))->where('leads.created_at', '<=', WorkspaceDay::endOf(self::day($to)))
                    ->selectRaw('count(*) as leads, count(*) filter (where '.LeadFunnel::stages()['qualified'].') as qualified')->toBase()->first();
                $leads = (int) ($row->leads ?? 0);

                return [
                    'value' => (string) $value, 'ads' => $group->count(), 'leads' => $leads, 'qualified' => (int) ($row->qualified ?? 0),
                    'qualified_rate' => $leads > 0 ? round((int) $row->qualified / $leads * 100, 1) : null,
                    'href' => '/leads?'.$query.'&'.http_build_query(['trait' => [$trait => (string) $value]]),
                ];
            })->sortByDesc('leads')->values()->all();
        }

        return $out;
    }

    /** @return list<array<string,mixed>> only creatives shared by two ads or more */
    /**
     * One content's ads grouped by platform family: what each platform says it brought (summed from its own ad-level snapshots,
     * null when it sent none, never zero) beside the leads we received through those ads. Platforms are never merged.
     *
     * @param  Collection<int,Ad>  $group
     * @param  Collection<int|string,object>  $crm  leads and qualified by ad_ref_id
     * @return list<array<string,mixed>>
     */
    private static function byPlatform($group, $crm, string $from, string $to): array
    {
        $platformOf = Campaign::query()->whereIn('id', $group->pluck('campaign_id'))->pluck('platform', 'id');
        $byFamily = $group->groupBy(fn ($ad) => PlatformCapabilities::sourceOf((string) ($platformOf[$ad->campaign_id] ?? '')) ?? (string) ($platformOf[$ad->campaign_id] ?? 'unknown'));

        return $byFamily->map(function ($ads, $family) use ($crm, $from, $to) {
            $snap = MetricSnapshot::query()->where('level', 'ad')->whereIn('ad_id', $ads->pluck('id'))->whereBetween('date', [$from, $to]);

            return [
                'platform' => $family,
                'ads' => $ads->count(),
                'claimed' => (clone $snap)->exists() ? (int) (clone $snap)->sum('leads') : null,
                'received' => (int) $ads->sum(fn ($ad) => (int) ($crm[$ad->id]->leads ?? 0)),
            ];
        })->values()->all();
    }

    public static function content(User $user, ?CarbonImmutable $today = null): array
    {
        $today ??= WorkspaceDay::today();
        $ads = Ad::query()->with('creative:id,uuid,external_id,name,format')->whereNotNull('creative_id')->whereNull('archived_at')
            ->whereIn('campaign_id', Campaign::query()->select('id'))->get(['id', 'uuid', 'creative_id', 'campaign_id'])->groupBy('creative_id');
        $ads = $ads->filter(fn ($g) => $g->count() >= 2 && $g->first()->creative?->external_id);

        if ($ads->isEmpty()) {
            return [];
        }

        $stats = (new CreativeAgent)->adStats($today);
        $all = $ads->flatten(1)->pluck('id');
        $crm = Lead::query()->visibleTo($user)->reorder()->whereIn('leads.ad_ref_id', $all)->where('leads.created_at', '>=', $today->subDays(29)->startOfDay())
            ->selectRaw('leads.ad_ref_id as ad, count(*) as leads, count(*) filter (where '.LeadFunnel::stages()['qualified'].') as qualified')
            ->groupBy('leads.ad_ref_id')->toBase()->get()->keyBy('ad');

        $from = $today->subDays(29)->toDateString();

        return $ads->map(function ($group) use ($stats, $crm, $user, $from, $today) {
            $sum = array_fill_keys(['imp3', 'clk3', 'imp7', 'clk7', 'imp14', 'clk14'], 0);
            $seen = false;
            $leads = $qualified = 0;
            foreach ($group as $ad) {
                foreach ($stats[$ad->id] ?? [] as $k => $v) {
                    $sum[$k] += $v;
                    $seen = true;
                }
                $leads += (int) ($crm[$ad->id]->leads ?? 0);
                $qualified += (int) ($crm[$ad->id]->qualified ?? 0);
            }
            $fatigue = $seen ? CreativeAgent::fatigue($sum) : null;
            $c = $group->first()->creative;

            return [
                'creative_id' => $c->external_id, 'name' => $c->name, 'format' => $c->format, 'ads' => $group->count(),
                'leads' => $leads, 'qualified' => $qualified,
                'fatigue' => $fatigue, 'fatigue_reason' => $fatigue === null ? ($seen ? 'too_little_data' : 'no_spend_data') : null,
                'href' => '/leads?'.http_build_query(['hier' => ['content' => $c->external_id]]),
                // How sure the attribution of this content's leads is, and each platform's own claim beside what we received.
                'attribution' => AdHierarchy::attribution(fn () => Lead::query()->visibleTo($user), ['content' => $c->external_id], $from, $today->toDateString())['classes'],
                'by_platform' => self::byPlatform($group, $crm, $from, $today->toDateString()),
                // One creative per ad is all that is stored: a dynamic multi-asset ad's separate asset claims are not provided.
                'asset_claims' => ['value' => null, 'reason' => 'not_stored_per_asset'],
            ];
        })->sortByDesc(fn (array $r) => [$r['fatigue'] ?? -1, $r['leads']])->values()->all();
    }

    /** @return array{total:int,attributed:array,direct:array,unknown:array} each with its count and the list it opens */
    public static function originSplit(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = Lead::query()->visibleTo($user)->reorder()->where('leads.created_at', '>=', WorkspaceDay::startOf(self::day($from)))->where('leads.created_at', '<=', WorkspaceDay::endOf(self::day($to)))
            ->selectRaw(LeadOrigins::caseSql().' as origin, count(*) as n')->groupByRaw('1')->toBase()->get()->pluck('n', 'origin');

        $parts = ['attributed' => ['tracked', 'campaign'], 'direct' => ['organic'], 'unknown' => ['paid_missing', 'untraceable']];
        $out = ['total' => (int) $rows->sum()];

        foreach ($parts as $name => $classes) {
            $out[$name] = [
                'count' => (int) collect($classes)->sum(fn ($c) => (int) ($rows[$c] ?? 0)),
                'classes' => $classes,
                'href' => '/leads?'.http_build_query(['date_from' => self::day($from), 'date_to' => self::day($to), 'origin' => $classes]),
            ];
        }

        return $out;
    }
}
