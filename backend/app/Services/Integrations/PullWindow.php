<?php

namespace App\Services\Integrations;

use App\Models\Integration;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * How far back a pull looks.
 *
 * After the first successful read, only what arrived since then is wanted, with days of slack so a row that failed to
 * be taken is offered again. An explicit history request, and a source that has never been read, have no lower bound.
 */
final class PullWindow
{
    public const SLACK_DAYS = 3;

    public static function since(Integration $integration): ?CarbonImmutable
    {
        // A catch-up asked for a date on purpose: that date is the window, with no slack and no "last read".
        $catchUp = $integration->config['catchup_from'] ?? null;

        if (is_string($catchUp) && $catchUp !== '') {
            try {
                return CarbonImmutable::parse($catchUp);
            } catch (Throwable) {
                // An unreadable date falls through to the ordinary window rather than reading everything.
            }
        }

        if ((bool) ($integration->config['all_history'] ?? false) || $integration->last_synced_at === null) {
            return null;
        }

        return CarbonImmutable::instance($integration->last_synced_at)->subDays(self::SLACK_DAYS);
    }

    /**
     * Rows that fall inside the window. A row whose time cannot be read is kept: dropping it would lose a lead for a
     * formatting reason, and the poll already skips rows it has taken.
     *
     * @param  array<int,mixed>  $rows
     * @return array<int,mixed>
     */
    public static function fresh(array $rows, ?CarbonInterface $since): array
    {
        if ($since === null) {
            return $rows;
        }

        return array_values(array_filter($rows, function ($row) use ($since) {
            $at = is_array($row) ? self::submittedAt($row) : null;

            return $at === null || $at->gte($since);
        }));
    }

    /** When the platform says the person asked; null when it does not say, or says something unreadable. */
    public static function submittedAt(array $row): ?CarbonImmutable
    {
        foreach (['created_time', 'create_time', 'submitted_at', 'created_at'] as $key) {
            $value = $row[$key] ?? null;

            if (! is_scalar($value) || blank($value)) {
                continue;
            }

            try {
                $number = is_numeric($value) ? (int) $value : null;
                $at = $number !== null
                    ? CarbonImmutable::createFromTimestamp($number > 100_000_000_000 ? intdiv($number, 1000) : $number)
                    : CarbonImmutable::parse((string) $value);
            } catch (Throwable) {
                return null;
            }

            // A date in the future or before these platforms existed is not one to file a lead under.
            return $at->year >= 2015 && $at->lte(now()->addDay()) ? $at->setTimezone(config('app.timezone')) : null;
        }

        return null;
    }
}
