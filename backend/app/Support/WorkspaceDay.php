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
        return CarbonImmutable::parse(now()->setTimezone(self::zone())->toDateString(), self::zone());
    }

    /** The first instant of a calendar day (Y-m-d) in the workspace's zone, as UTC: what "from that day" compares stored times with. */
    public static function startOf(string $date): Carbon
    {
        return Carbon::parse($date, self::zone())->startOfDay()->utc();
    }

    /** The last instant of a calendar day (Y-m-d) in the workspace's zone, as UTC. */
    public static function endOf(string $date): Carbon
    {
        return Carbon::parse($date, self::zone())->endOfDay()->utc();
    }

    /** The zone as a safe SQL literal: only a real zone name is ever put into a query. */
    private static function sqlZone(): string
    {
        $zone = self::zone();

        return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
    }

    /** A stored UTC time as the workspace's calendar day (a `date`), for grouping a series by day. */
    public static function sqlDay(string $column): string
    {
        return "((({$column}) at time zone 'UTC') at time zone '".self::sqlZone()."')::date";
    }

    /** The first instant, as UTC, of the workspace day `$n` days ago (0 = today). */
    public static function daysAgo(int $n): Carbon
    {
        return now()->setTimezone(self::zone())->startOfDay()->subDays($n)->utc();
    }

    /** The last `$days` workspace days as Y-m-d, oldest first, today last: the keys of a zero-filled series. @return list<string> */
    public static function lastDays(int $days): array
    {
        $today = now()->setTimezone(self::zone());

        return array_map(fn (int $ago) => $today->copy()->subDays($ago)->toDateString(), range($days - 1, 0));
    }

    /** A UTC instant as the workspace's calendar date (Y-m-d): what to print for a window's edges and to key a series by day. */
    public static function date(\DateTimeInterface $instant): string
    {
        return Carbon::instance($instant)->setTimezone(self::zone())->toDateString();
    }

    /**
     * The last `$days` workspace days as two UTC instants: the start of the first day and the end of today. Both are
     * what stored times are compared with; print their edges with `date()`, never with `toDateString()` on the UTC instant.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function window(int $days): array
    {
        return [self::daysAgo(max(0, $days - 1)), self::end()];
    }

    /** Every workspace calendar date from the day of `$from` to the day of `$to`, as Y-m-d. @return list<string> */
    public static function datesBetween(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $day = Carbon::parse(self::date($from));
        $last = Carbon::parse(self::date($to));
        $out = [];

        for (; $day->lte($last); $day->addDay()) {
            $out[] = $day->toDateString();
        }

        return $out;
    }

    public static function zone(): string
    {
        return (string) (app(TenantContext::class)->get()?->settings?->timezone ?: 'UTC');
    }
}
