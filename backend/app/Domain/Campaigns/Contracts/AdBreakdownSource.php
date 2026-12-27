<?php

namespace App\Domain\Campaigns\Contracts;

use App\Models\AdAccount;
use App\Models\AdConnection;
use Carbon\CarbonInterface;

/**
 * A platform that can say where and how delivery went. Optional: an adapter that does not implement it simply has no
 * breakdowns, and the screen shows dashes. A row carries only what the platform reported; everything else is null.
 */
interface AdBreakdownSource
{
    /** @return list<string> the dimensions this platform offers, of geo, placement, device, video */
    public function breakdownDimensions(): array;

    /**
     * @return list<array{dimension: string, value: string, campaign_external_id: string, date: string, spend_minor: ?int, impressions: ?int, clicks: ?int, leads: ?int, video_views: ?int, video_completed: ?int, currency: ?string}>
     */
    public function breakdowns(AdConnection $connection, AdAccount $account, CarbonInterface $from, CarbonInterface $to): array;
}
