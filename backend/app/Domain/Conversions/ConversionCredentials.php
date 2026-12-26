<?php

namespace App\Domain\Conversions;

use App\Domain\Campaigns\AdOAuth;
use App\Models\AdConnection;
use App\Models\Integration;

/**
 * The credentials a conversion upload needs, from wherever the workspace gave
 * them: the lead-source integration first (where they always lived), then the
 * ad connection's credentials and settings. Never logged, never returned.
 *
 * A connection made by approval holds only the tokens the approval produced; the platform's own app keys live in the
 * console. Those are read through the connection at the moment of use, so a workspace never types (or stores) a
 * second copy of a secret it already approved.
 */
final class ConversionCredentials
{
    /** The secrets an approval can supply, by the names the exporters read. */
    private const FROM_APPROVAL = ['access_token', 'access_token_secret', 'refresh_token', 'app_id', 'secret', 'client_id', 'client_secret', 'developer_token', 'consumer_key', 'consumer_secret'];

    /** @param  bool  $fresh  a send: ask the platform for a current token; a status check only reads what is held */
    public static function for(string $platform, bool $fresh = false): ?array
    {
        $integration = Integration::query()->where('provider', $platform)->where('is_active', true)->first();
        $connection = AdConnection::query()->where('platform', $platform)->where('is_active', true)->first();

        return self::merge($integration, $connection, $fresh);
    }

    /**
     * The same answer as for(), for several platforms in two queries instead of two per platform (a status check only).
     *
     * @param  list<string>  $platforms
     * @return array<string,?array<string,mixed>>
     */
    public static function forMany(array $platforms): array
    {
        $integrations = Integration::query()->whereIn('provider', $platforms)->where('is_active', true)->get()->groupBy('provider');
        $connections = AdConnection::query()->whereIn('platform', $platforms)->where('is_active', true)->get()->groupBy('platform');

        $out = [];
        foreach ($platforms as $platform) {
            $out[$platform] = self::merge($integrations->get($platform)?->first(), $connections->get($platform)?->first(), false);
        }

        return $out;
    }

    private static function merge(?Integration $integration, ?AdConnection $connection, bool $fresh): ?array
    {
        $merged = array_merge(
            $connection ? array_merge((array) ($connection->config ?? []), (array) ($connection->credentials ?? []), self::approved($connection, $fresh)) : [],
            (array) ($integration?->credentials ?? []),
        );

        return $merged === [] ? null : $merged;
    }

    /** @return array<string,string> */
    private static function approved(AdConnection $connection, bool $fresh): array
    {
        if ($connection->setting('via') !== 'oauth') {
            return [];
        }

        $out = [];
        foreach (self::FROM_APPROVAL as $key) {
            $value = $connection->credential($key);

            if (filled($value)) {
                $out[$key] = (string) $value;
            }
        }

        if ($fresh && filled($token = app(AdOAuth::class)->accessToken($connection))) {
            $out['access_token'] = $token;
        }

        return $out;
    }
}
