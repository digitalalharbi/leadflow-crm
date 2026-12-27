<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Where "today" starts and ends for the workspace being served, as UTC moments to compare stored times with.
 *
 * Times are stored in UTC, so `now()->startOfDay()` is 03:00 in Riyadh: a lead that arrived at 01:00 was missing
 * from "today" and a 23:00 follow-up slipped out of it. The zone is the workspace's own setting.
 */
class WorkspaceDay
{
    public static function start(): Carbon
    {
        return now()->setTimezone(self::zone())->startOfDay()->utc();
    }

    public static function end(): Carbon
    {
        return now()->setTimezone(self::zone())->endOfDay()->utc();
    }

    /**
     * The workspace's calendar date as a midnight, for rules that count whole days back from today: at 23:30 UTC it is
     * already tomorrow in Riyadh, and `CarbonImmutable::today()` (UTC) would still say today.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now()->setTimezone(self::zone())->toDateString());
    }

    public static function zone(): string
    {
        return (string) (app(TenantContext::class)->get()?->settings?->timezone ?: 'UTC');
    }
}
