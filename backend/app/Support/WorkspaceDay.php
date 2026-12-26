<?php

namespace App\Support;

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

    /** The workspace's own date (Y-m-d) `$days` days back from today: the one place a window's first day is decided. */
    public static function daysAgo(int $days): string
    {
        return now()->setTimezone(self::zone())->subDays($days)->toDateString();
    }

    /** Where a workspace-local date (Y-m-d) starts, as a UTC moment to compare stored times with. */
    public static function startOf(string $date): Carbon
    {
        return Carbon::parse($date, self::zone())->startOfDay()->utc();
    }

    public static function zone(): string
    {
        return (string) (app(TenantContext::class)->get()?->settings?->timezone ?: 'UTC');
    }
}
