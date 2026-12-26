<?php

namespace App\Domain\Tracking;

use App\Models\Lead;
use Illuminate\Support\Carbon;

/**
 * Where did each lead come from — said honestly, in five classes.
 *
 *   tracked       came through one of our tracking links
 *   campaign      no link, but the source named its campaign, ad set or ad (an instant form, a sheet column, a UTM)
 *   organic       said to be organic, a direct or referral visit, or a visit to our own page with no link
 *   untraceable   a chat, a phone call, a manual or imported row: there was never anything to trace
 *   paid_missing  from a paid platform and carrying nothing at all about its campaign — the only class that is a gap
 *
 * Only `paid_missing` is ever called a problem, and only for a platform that can supply what is missing
 * (`PlatformCapabilities`). Organic and untraceable leads are a fact about how people arrive, not a defect.
 */
class LeadOrigins
{
    public const CLASSES = ['tracked', 'campaign', 'organic', 'untraceable', 'paid_missing'];

    /** The SQL that puts a lead in its class: evaluated in order, first match wins. */
    public static function caseSql(): string
    {
        $paid = implode(',', array_map(fn (string $p) => "'".$p."'", PlatformCapabilities::paidValues()));

        return "CASE
            WHEN first_touch_link_id IS NOT NULL OR last_touch_link_id IS NOT NULL THEN 'tracked'
            WHEN lower(coalesce(provider_payload->>'is_organic', provider_payload->'values'->>'is_organic', '')) IN ('true','1') THEN 'organic'
            WHEN campaign_ref_id IS NOT NULL OR coalesce(campaign_name,'') <> '' OR coalesce(campaign_id,'') <> ''
              OR coalesce(adset_id,'') <> '' OR coalesce(ad_id,'') <> '' OR coalesce(utm_campaign,'') <> '' THEN 'campaign'
            WHEN lower(coalesce(utm_medium,'')) IN ('organic','direct','referral') OR platform IN ('website','landing_page') THEN 'organic'
            WHEN platform IN ({$paid}) THEN 'paid_missing'
            ELSE 'untraceable'
        END";
    }

    /** Narrow a lead query to some origin classes; an unknown class matches nothing (never trusted into SQL). */
    public static function apply($query, array $classes)
    {
        $classes = array_values(array_intersect(self::CLASSES, array_map('strval', $classes)));

        return $classes === [] ? $query->whereRaw('1 = 0') : $query->whereRaw('('.self::caseSql().') in ('.implode(',', array_fill(0, count($classes), '?')).')', $classes);
    }

    /**
     * @return array{days:int,total:int,classes:array<string,int>,paid:array{leads:int,missing:int,percent:?float},platforms:list<array<string,mixed>>}
     */
    public function build(Carbon $from, Carbon $to, ?int $projectId = null): array
    {
        $rows = Lead::query()->reorder()->whereBetween('created_at', [$from, $to])
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->selectRaw("coalesce(platform,'') as platform, coalesce(provider,'') as provider, ".self::caseSql()." as origin,
                count(*) as n, count(*) filter (where coalesce(utm_source,'') = '' and coalesce(utm_campaign,'') = '') as no_utm")
            ->groupByRaw('1, 2, 3')->get();

        $classes = array_fill_keys(self::CLASSES, 0);
        $by = [];

        foreach ($rows as $row) {
            $source = PlatformCapabilities::sourceOf((string) $row->platform) ?? 'other';
            $by[$source] ??= ['platform' => $source, 'leads' => 0, 'classes' => array_fill_keys(self::CLASSES, 0), 'no_utm' => 0, 'providers' => []];
            $by[$source]['leads'] += (int) $row->n;
            $by[$source]['classes'][$row->origin] += (int) $row->n;
            $classes[$row->origin] += (int) $row->n;

            // A UTM is expected only where a link or a missing campaign makes it the way to know.
            if (in_array($row->origin, ['tracked', 'paid_missing'], true)) {
                $by[$source]['no_utm'] += (int) $row->no_utm;
            }

            if ($row->origin === 'paid_missing') {
                $by[$source]['providers'][(string) $row->provider] = ($by[$source]['providers'][(string) $row->provider] ?? 0) + (int) $row->n;
            }
        }

        $platforms = [];
        $paidLeads = 0;

        foreach ($by as $source => $p) {
            $paid = PlatformCapabilities::isPaid($source);
            $missing = $p['classes']['paid_missing'];
            $paidLeads += $paid ? $p['leads'] : 0;
            arsort($p['providers']);
            $provider = (string) (array_key_first($p['providers']) ?? '');

            $platforms[] = [
                'platform' => $source,
                'paid' => $paid,
                'leads' => $p['leads'],
                'classes' => $p['classes'],
                'missing' => $missing,
                'missing_percent' => $paid && $p['leads'] > 0 ? round($missing / $p['leads'] * 100, 1) : null,
                'no_utm' => $p['no_utm'],
                'action' => $missing > 0 ? PlatformCapabilities::actionFor($source, $provider) : null,
                'lacks' => $missing > 0 ? PlatformCapabilities::lacksFor($source) : [],
            ];
        }

        usort($platforms, fn (array $a, array $b) => [$b['missing'], $b['leads']] <=> [$a['missing'], $a['leads']]);

        $missingTotal = $classes['paid_missing'];

        return [
            'days' => (int) max(1, $from->diffInDays($to)),
            'total' => array_sum($classes),
            'classes' => $classes,
            'paid' => ['leads' => $paidLeads, 'missing' => $missingTotal, 'percent' => $paidLeads > 0 ? round($missingTotal / $paidLeads * 100, 1) : null],
            'platforms' => $platforms,
        ];
    }
}
