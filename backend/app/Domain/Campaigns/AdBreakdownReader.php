<?php

namespace App\Domain\Campaigns;

use App\Models\AdBreakdownSnapshot;
use App\Models\Campaign;
use App\Support\WorkspaceDay;
use Carbon\CarbonInterface;

/**
 * One campaign's breakdown, ranked by what the platform reported. A figure the platform never reported stays null:
 * SUM over only-null rows is null, so "no video data" never reads as zero views. The tenant scope on the model keeps
 * another workspace's rows out of every query here.
 */
class AdBreakdownReader
{
    private const FIELDS = ['spend_minor', 'impressions', 'clicks', 'leads', 'video_views', 'video_completed'];

    /** @return array{dimension: string, offered: bool, rows: list<array<string, mixed>>} */
    public function forCampaign(Campaign $campaign, string $dimension, CarbonInterface $from, CarbonInterface $to): array
    {
        $query = AdBreakdownSnapshot::query()
            ->where('campaign_id', $campaign->id)
            ->where('dimension', $dimension)
            ->whereBetween('date', [WorkspaceDay::date($from), WorkspaceDay::date($to)])
            ->selectRaw('dimension_value as value, max(currency) as currency, '.implode(', ', array_map(fn ($f) => "sum({$f}) as {$f}", self::FIELDS)))
            ->groupBy('dimension_value')
            ->orderByRaw('sum(impressions) desc nulls last')
            ->limit(50);

        $rows = $query->get()->map(function ($r) {
            $row = ['value' => (string) $r->value, 'currency' => $r->currency];
            foreach (self::FIELDS as $f) {
                $row[$f] = $r->{$f} === null ? null : (int) $r->{$f};
            }

            return $row;
        })->all();

        return ['dimension' => $dimension, 'offered' => $rows !== [], 'rows' => $rows];
    }
}
