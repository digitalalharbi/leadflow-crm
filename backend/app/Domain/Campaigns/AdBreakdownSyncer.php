<?php

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Contracts\AdBreakdownSource;
use App\Models\AdAccount;
use App\Models\AdBreakdownSnapshot;
use App\Models\AdConnection;
use App\Models\Campaign;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Stores what an adapter's `breakdowns()` returns, one row per campaign, day, dimension and value. Re-running overwrites. */
class AdBreakdownSyncer
{
    /** @return array{rows: int, dimensions: list<string>} */
    public function run(object $adapter, AdConnection $connection, AdAccount $account, CarbonInterface $from, CarbonInterface $to): array
    {
        if (! $adapter instanceof AdBreakdownSource) {
            return ['rows' => 0, 'dimensions' => []];
        }

        $rows = $adapter->breakdowns($connection, $account, $from, $to);
        $campaigns = Campaign::query()->where('platform', $account->platform)->whereNotNull('external_id')->pluck('id', 'external_id');
        $stored = 0;

        DB::transaction(function () use ($rows, $campaigns, $account, $adapter, &$stored) {
            foreach ($rows as $row) {
                if (! in_array($row['dimension'] ?? null, AdBreakdownSnapshot::DIMENSIONS, true) || ($row['date'] ?? '') === '' || ($row['value'] ?? '') === '') {
                    continue;
                }

                $external = (string) ($row['campaign_external_id'] ?? '');

                AdBreakdownSnapshot::query()->updateOrCreate(
                    [
                        'ad_account_id' => $account->id,
                        'campaign_external_id' => $external,
                        'date' => $row['date'],
                        'dimension' => $row['dimension'],
                        'dimension_value' => mb_substr((string) $row['value'], 0, 160),
                    ],
                    [
                        'campaign_id' => $campaigns[$external] ?? null,
                        'platform' => $adapter->platform(),
                        'spend_minor' => $row['spend_minor'] ?? null,
                        'impressions' => $row['impressions'] ?? null,
                        'clicks' => $row['clicks'] ?? null,
                        'leads' => $row['leads'] ?? null,
                        'video_views' => $row['video_views'] ?? null,
                        'video_completed' => $row['video_completed'] ?? null,
                        'currency' => $row['currency'] ?? $account->currency,
                    ],
                );
                $stored++;
            }
        });

        return ['rows' => $stored, 'dimensions' => $adapter->breakdownDimensions()];
    }
}
