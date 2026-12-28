<?php

namespace App\Domain\Campaigns;

use App\Domain\Agents\CreativeAgent;
use App\Domain\Analytics\LeadFunnel;
use App\Models\Ad;
use App\Models\CreativeDraft;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Support\WorkspaceDay;
use Carbon\CarbonImmutable;

/**
 * Every ad, judged by what it brought: preview, platform, campaign, spend, CTR,
 * qualified leads, won leads, revenue, fatigue — and its drafts.
 *
 * Clicks are the platform's figure; qualified, won and revenue are ours. An ad
 * with a fine CTR and no qualified lead is the case this screen exists to show.
 */
final class CreativePerformance
{
    public function __construct(private CreativeAgent $creative) {}

    /** @return list<array<string, mixed>> */
    public function rows(int $days = 30, ?string $platform = null, ?int $campaignId = null, ?CarbonImmutable $end = null): array
    {
        $to = $end ?? WorkspaceDay::today();
        $from = $to->subDays($days - 1);

        $ads = Ad::query()->with(['creative', 'campaign:id,uuid,name,platform,currency,external_id', 'adSet:id,uuid,name,external_id'])
            ->whereNull('archived_at')
            ->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId))
            ->when($platform, fn ($q) => $q->whereHas('campaign', fn ($c) => $c->where('platform', $platform)))
            ->limit(300)->get();

        if ($ads->isEmpty()) {
            return [];
        }

        $ids = $ads->pluck('id');

        $platformNumbers = MetricSnapshot::query()->whereIn('ad_id', $ids)
            ->whereBetween('date', [WorkspaceDay::date($from), WorkspaceDay::date($to)])
            ->selectRaw('ad_id, sum(spend_minor) as spend, sum(impressions) as impressions, sum(clicks) as clicks, sum(video_views) as video_views, sum(video_p25) as video_p25, sum(video_p50) as video_p50, sum(video_p75) as video_p75, sum(video_p100) as video_p100')
            ->groupBy('ad_id')->get()->keyBy('ad_id');

        // Reach and frequency are distinct-people figures per day: the latest day the platform reported one, never a sum over days.
        $reach = MetricSnapshot::query()->whereIn('ad_id', $ids)->whereNotNull('reach')
            ->whereBetween('date', [WorkspaceDay::date($from), WorkspaceDay::date($to)])
            ->orderBy('ad_id')->orderByDesc('date')->get(['ad_id', 'date', 'reach', 'frequency'])->unique('ad_id')->keyBy('ad_id');

        // "Qualified" is the one funnel rule every other screen uses, and revenue is what won leads were worth, nothing else.
        $crm = Lead::query()->whereIn('ad_ref_id', $ids)
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])
            // "qualified" and "won" come from the funnel's own conditions, so an ad's row equals the funnel's.
            ->selectRaw('ad_ref_id, '.LeadFunnel::aggregateSelect(['leads', 'qualified', 'won']).", count(*) filter (where status = 'lost') as lost, ".DealRevenue::select())
            ->groupBy('ad_ref_id')->get()->keyBy('ad_ref_id');

        // Why the ones that were lost were lost: the reason the rep chose, joined with the lead's own tenant.
        $lostBy = Lead::query()->whereIn('leads.ad_ref_id', $ids)->where('leads.status', 'lost')
            ->whereBetween('leads.created_at', [$from->startOfDay(), $to->endOfDay()])
            ->leftJoin('lost_reasons', fn ($j) => $j->on('lost_reasons.id', '=', 'leads.lost_reason_id')->on('lost_reasons.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("leads.ad_ref_id as ad, coalesce(lost_reasons.key, 'unspecified') as reason, max(lost_reasons.label) as label, count(*) as total")
            ->groupByRaw("leads.ad_ref_id, coalesce(lost_reasons.key, 'unspecified')")
            ->reorder()->toBase()->get()->sortByDesc('total')->groupBy('ad');

        $fatigue = $this->creative->adStats($to);
        $drafts = CreativeDraft::query()->whereIn('ad_id', $ids)->where('status', 'draft')
            ->selectRaw('ad_id, count(*) as n')->groupBy('ad_id')->pluck('n', 'ad_id');

        return $ads->map(function (Ad $ad) use ($reach, $platformNumbers, $crm, $fatigue, $drafts, $lostBy) {
            $p = $platformNumbers->get($ad->id);
            $c = $crm->get($ad->id);
            $impressions = (int) ($p->impressions ?? 0);
            $spendMinor = $p ? (int) $p->spend : null;
            $qualified = (int) ($c->qualified ?? 0);
            $money = DealRevenue::figures((int) ($c->leads ?? 0), (int) ($c->won ?? 0), (int) ($c->won_priced ?? 0), (int) ($c->revenue_minor ?? 0), $spendMinor);

            return [
                'id' => $ad->uuid,
                'external_id' => $ad->external_id,
                'name' => $ad->name,
                'status' => $ad->status,
                'platform' => $ad->campaign?->platform,
                'campaign' => $ad->campaign ? ['id' => $ad->campaign->uuid, 'name' => $ad->campaign->name] : null,
                'ad_set' => $ad->adSet ? ['id' => $ad->adSet->uuid, 'name' => $ad->adSet->name] : null,
                'on_platform' => $ad->external_id !== null,
                'creative' => $ad->creative ? [
                    'external_id' => $ad->creative->external_id,
                    'format' => $ad->creative->format,
                    'headline' => $ad->creative->headline,
                    'body' => $ad->creative->body,
                    'thumbnail_url' => $ad->creative->thumbnail_url ?? $ad->creative->media_url,
                ] : null,
                // Absent (null) when the platform did not report it; a reported zero stays 0. Reach is one day's own figure, not a total.
                'reach' => ($r = $reach->get($ad->id)) ? ['date' => $r->date->toDateString(), 'value' => (int) $r->reach, 'frequency' => $r->frequency === null ? null : (float) $r->frequency] : null,
                'video' => $p && $p->video_views !== null ? ['views' => (int) $p->video_views, 'p25' => $this->n($p->video_p25), 'p50' => $this->n($p->video_p50), 'p75' => $this->n($p->video_p75), 'p100' => $this->n($p->video_p100)] : null,
                'spend' => $spendMinor !== null ? round($spendMinor / 100, 2) : null,
                'impressions' => $p ? $impressions : null,
                'clicks' => $p ? (int) $p->clicks : null,
                'ctr' => $impressions > 0 ? round(((int) $p->clicks) / $impressions * 100, 2) : null,
                'leads' => (int) ($c->leads ?? 0),
                'qualified' => $qualified,
                'won' => (int) ($c->won ?? 0),
                'lost' => (int) ($c->lost ?? 0),
                'lost_reasons' => ($lostBy[$ad->id] ?? collect())->take(3)
                    ->map(fn ($r) => ['key' => $r->reason, 'label' => $r->label, 'count' => (int) $r->total])->all(),
                // Recorded deal values of the won leads; absent, not zero, when they carry none. Profit is revenue minus this ad's spend.
                'revenue' => $money['revenue'],
                'profit' => $money['profit'],
                'roas' => $money['roas'],
                'won_unpriced' => $money['won_unpriced'],
                'cpql' => $spendMinor !== null && $qualified > 0 ? round($spendMinor / $qualified / 100, 2) : null,
                'fatigue' => isset($fatigue[$ad->id]) ? CreativeAgent::fatigue($fatigue[$ad->id]) : null,
                'drafts' => (int) ($drafts[$ad->id] ?? 0),
            ];
        })->sortByDesc(fn ($r) => [$r['qualified'], $r['leads']])->values()->all();
    }

    private function n(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }
}
