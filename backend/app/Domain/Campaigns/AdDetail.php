<?php

namespace App\Domain\Campaigns;

use App\Domain\Tracking\PlatformCapabilities;
use App\Models\Ad;
use App\Models\Campaign;
use App\Models\MetricSnapshot;

/**
 * One synced ad by its platform id: the creative as the platform holds it, the campaign's budget and schedule, the ad's
 * spend day by day, and which metrics this platform can give and which of them we keep. Read through the models, so
 * another workspace's ad, or one outside the person's projects, is simply not found.
 */
final class AdDetail
{
    public static function find(string $source, string $adId): ?Ad
    {
        $family = PlatformCapabilities::sourceOf($source) ?? $source;
        $platforms = PlatformCapabilities::valuesOf($family) ?: [$family];

        return Ad::query()->with(['creative', 'adSet', 'campaign.account'])
            ->where('external_id', $adId)
            ->whereIn('campaign_id', Campaign::query()->whereIn('platform', $platforms)->select('id'))
            ->first();
    }

    /** @return array<string,mixed> */
    public static function present(Ad $ad, int $days = 30): array
    {
        $c = $ad->campaign;
        $family = PlatformCapabilities::sourceOf($c->platform) ?? $c->platform;
        $cr = $ad->creative;
        $minor = fn (?int $v) => $v === null ? null : round($v / 100, 2);
        $from = now()->subDays($days - 1)->toDateString();

        $daily = MetricSnapshot::query()->where('level', 'ad')->where('ad_id', $ad->id)->whereBetween('date', [$from, now()->toDateString()])
            ->orderBy('date')->get(['date', 'spend_minor', 'impressions', 'clicks', 'currency'])
            ->map(fn ($r) => ['date' => $r->date->toDateString(), 'spend' => $minor($r->spend_minor), 'impressions' => $r->impressions, 'clicks' => $r->clicks, 'currency' => $r->currency])->all();

        $spentToDate = MetricSnapshot::query()->where('level', 'campaign')->where('campaign_id', $c->id)->sum('spend_minor');
        $hasCampaignSpend = MetricSnapshot::query()->where('level', 'campaign')->where('campaign_id', $c->id)->exists();

        return [
            'id' => $ad->external_id,
            'name' => $ad->name,
            'status' => $ad->status,
            'platform' => $family,
            'campaign' => ['id' => $c->external_id, 'name' => $c->name, 'objective' => $c->objective, 'status' => $c->status],
            'ad_set' => $ad->adSet ? ['id' => $ad->adSet->external_id, 'name' => $ad->adSet->name, 'daily_budget' => $minor($ad->adSet->daily_budget_minor)] : null,
            'account' => $c->account ? ['id' => $c->account->external_id, 'name' => $c->account->name] : null,
            'preview' => $cr ? [
                'format' => $cr->format, 'headline' => $cr->headline, 'body' => $cr->body, 'call_to_action' => $cr->call_to_action,
                'media_url' => $cr->media_url, 'thumbnail_url' => $cr->thumbnail_url,
            ] : null,
            'budget' => [
                'daily' => $minor($c->daily_budget_minor), 'lifetime' => $minor($c->lifetime_budget_minor), 'currency' => $c->currency,
                // Spent to date is the campaign's own snapshots; a remainder only when there is both a lifetime budget and spend rows.
                'spent_to_date' => $hasCampaignSpend ? $minor((int) $spentToDate) : null,
                'remaining' => $hasCampaignSpend && $c->lifetime_budget_minor !== null ? $minor(max(0, $c->lifetime_budget_minor - (int) $spentToDate)) : null,
            ],
            'schedule' => ['starts_at' => $c->starts_at?->toIso8601String(), 'ends_at' => $c->ends_at?->toIso8601String()],
            'daily' => $daily,
            'availability' => AdMetricAvailability::for($family) + [],
            'availability_basis' => AdMetricAvailability::BASIS,
        ];
    }
}
