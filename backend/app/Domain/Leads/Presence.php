<?php

namespace App\Domain\Leads;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Observed presence: when a signed-in person last made a request. Kept in the cache, never in the database, so a request
 * costs no query (the per-screen query budgets stay equal) and nothing about a person is stored beyond a day.
 */
final class Presence
{
    public const REFRESH_MINUTES = 5;

    private const TTL_HOURS = 24;

    private static function key(User $user): string
    {
        return 'presence:'.$user->tenant_id.':'.$user->id;
    }

    /** Marks the person present, at most once per refresh window. */
    public static function touch(User $user): void
    {
        $seen = self::at($user);

        if ($seen === null || $seen->lt(now()->subMinutes(self::REFRESH_MINUTES))) {
            Cache::put(self::key($user), now()->getTimestamp(), now()->addHours(self::TTL_HOURS));
        }
    }

    public static function at(User $user): ?Carbon
    {
        $ts = Cache::get(self::key($user));

        return $ts === null ? null : Carbon::createFromTimestamp((int) $ts);
    }
}
