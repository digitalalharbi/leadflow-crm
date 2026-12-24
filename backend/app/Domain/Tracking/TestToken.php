<?php

namespace App\Domain\Tracking;

/**
 * The "safe test" of a link: opening it with this parameter goes to the real destination and records nothing, so a
 * marketer checking a link on a live campaign does not add a click to its numbers. Derived from the link's own token
 * and the app key — it cannot be used to read or change anything, only to not be counted.
 */
final class TestToken
{
    public static function for(string $token): string
    {
        return substr(hash_hmac('sha256', 'link-test:'.$token, (string) config('app.key')), 0, 16);
    }

    public static function valid(string $token, string $given): bool
    {
        return $given !== '' && hash_equals(self::for($token), $given);
    }
}
