<?php

namespace App\Domain\Tracking;

use App\Domain\Leads\LeadCounters;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Support\WorkspaceDay;
use Illuminate\Support\Carbon;

/**
 * How each customer arrived, by the first door they came through, so "direct" and "unknown" are two different words:
 *
 *   qr > link > form (a page or form of ours) > platform (an ad platform's own form, ids from the source) > marked (UTM or a
 *   click id, nothing else) > direct (arrived with no mark at all and names no platform) > unknown (names a platform, can be
 *   traced no further).
 *
 * One CASE decides it and the rows count by it, so the levels add up to the eligible leads — the same rule the links centre uses
 * (`attribution_eligible`: no manual entry, no imported history, no merged duplicate). It also says how well the marks arrive:
 * the share of each platform's leads that carry its own click id, and the share that carry UTM source and campaign. A rate with
 * nobody behind it is null, never zero.
 */
final class EntryLevels
{
    public const LEVELS = ['qr', 'link', 'form', 'platform', 'marked', 'direct', 'unknown'];

    /** platform => the click id that platform puts on its own clicks */
    private const CLICK_ID = ['meta' => 'fbclid', 'tiktok' => 'ttclid', 'snapchat' => 'sccid', 'google' => 'gclid', 'linkedin' => 'li_fat_id', 'x' => 'twclid'];

    /** The one rule that decides a lead's door: the counts here and the list behind each count (`entry_level`) both read it. */
    public static function caseSql(): string
    {
        return "case
            when leads.first_touch_link_id is not null and (select tl.kind from tracking_links tl where tl.id = leads.first_touch_link_id and tl.tenant_id = leads.tenant_id) = 'qr' then 'qr'
            when leads.first_touch_link_id is not null then 'link'
            when leads.landing_form_id is not null then 'form'
            when coalesce(nullif(leads.form_id, ''), nullif(leads.campaign_id, ''), nullif(leads.ad_id, '')) is not null then 'platform'
            when nullif(leads.utm_source, '') is not null or nullif(leads.click_id, '') is not null then 'marked'
            when coalesce(nullif(lower(leads.platform), ''), 'direct') in ('direct', 'website') then 'direct'
            else 'unknown' end";
    }

    /** @return array<string,mixed> */
    public function for(Carbon $from, Carbon $to): array
    {
        $base = fn () => Lead::query()->reorder()->whereBetween('leads.created_at', [$from, $to])->whereRaw(LeadCounters::rule('attribution_eligible'));

        $case = self::caseSql();

        $counts = $base()->selectRaw("{$case} as level, count(*) as n")->groupBy('level')->pluck('n', 'level');
        $total = (int) $counts->sum();

        $window = http_build_query(['date_from' => WorkspaceDay::date($from), 'date_to' => WorkspaceDay::date($to)]);
        $levels = array_map(fn (string $k) => ['key' => $k, 'href' => '/leads?entry_level='.$k.'&'.$window, 'leads' => (int) ($counts[$k] ?? 0), 'share' => $total > 0 ? round(($counts[$k] ?? 0) / $total * 100, 1) : null], self::LEVELS);

        $coverage = [];

        foreach (self::CLICK_ID as $platform => $id) {
            $row = $base()->whereRaw('lower(leads.platform) = ?', [$platform])->selectRaw('count(*) as n, count(*) filter (where jsonb_exists(leads.click_ids, ?) or (leads.click_id is not null and leads.click_id <> \'\')) as with_id', [$id])->first();
            $n = (int) ($row->n ?? 0);

            if ($n > 0) {
                $coverage[] = ['platform' => $platform, 'click_id' => $id, 'leads' => $n, 'with_id' => (int) $row->with_id, 'rate' => round((int) $row->with_id / $n * 100, 1)];
            }
        }

        $utm = $base()->selectRaw("count(*) as n, count(*) filter (where nullif(leads.utm_source, '') is not null and nullif(leads.utm_campaign, '') is not null) as with_utm")->first();

        // Each of our pages and forms as a door of its own: how many came through it, and how many of those carried UTM and a click id.
        $pages = $base()->whereNotNull('leads.landing_form_id')
            ->selectRaw("leads.landing_form_id as id, count(*) as n, count(*) filter (where nullif(leads.utm_source, '') is not null and nullif(leads.utm_campaign, '') is not null) as with_utm, count(*) filter (where (leads.click_id is not null and leads.click_id <> '') or (leads.click_ids is not null and leads.click_ids::text not in ('{}', 'null', '[]'))) as with_click")
            ->groupBy('leads.landing_form_id')->orderByDesc('n')->limit(12)->get();
        $names = LandingForm::query()->whereIn('id', $pages->pluck('id'))->pluck('name', 'id');
        $uuids = LandingForm::query()->whereIn('id', $pages->pluck('id'))->pluck('uuid', 'id');

        return [
            'pages' => $pages->map(fn ($r) => [
                'id' => $uuids[$r->id] ?? null, 'name' => $names[$r->id] ?? null, 'leads' => (int) $r->n,
                'utm_rate' => $r->n > 0 ? round($r->with_utm / $r->n * 100, 1) : null,
                'click_id_rate' => $r->n > 0 ? round($r->with_click / $r->n * 100, 1) : null,
            ])->all(),
            'total' => $total,
            'levels' => $levels,
            'click_ids' => $coverage,
            'utm' => ['leads' => (int) ($utm->n ?? 0), 'complete' => (int) ($utm->with_utm ?? 0), 'rate' => ($utm->n ?? 0) > 0 ? round($utm->with_utm / $utm->n * 100, 1) : null],
        ];
    }
}
