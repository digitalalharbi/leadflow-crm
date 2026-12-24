<?php

namespace App\Domain\Tracking\Destinations;

use App\Domain\Campaigns\AdOAuth;
use App\Models\AdConnection;
use App\Models\TrackingDestination;

/**
 * The server credential of a destination, from where the workspace already gave it.
 *
 * A destination that sends events to the platform whose ad account the workspace approved needs no second entry of the
 * same secret: Meta's Conversions API and TikTok's Events API take the approval's access token. A credential typed on
 * the destination itself still wins (it is the workspace's explicit choice), and an approval is only ever read for the
 * destination's own workspace, so one workspace's token can never reach another's destination.
 *
 * Never logged, never returned: callers learn the *names* of what was derived, not a value.
 */
final class DestinationCredentials
{
    /** destination kind => credentials the approval of the same platform can supply */
    public const DERIVABLE = ['meta' => ['access_token'], 'tiktok' => ['access_token']];

    /** @return list<string> the credential names this destination would read from the approval */
    public static function derivedKeys(TrackingDestination $destination): array
    {
        $held = array_filter((array) $destination->credentials, 'filled');
        $wanted = array_values(array_diff(self::DERIVABLE[$destination->kind] ?? [], array_keys($held)));

        if ($wanted === []) {
            return [];
        }

        $connection = self::connection($destination);

        return $connection !== null && filled($connection->credentials) ? $wanted : [];
    }

    /**
     * What the destination sends with: its own credentials, then what the approval supplies for the rest.
     *
     * @param  bool  $fresh  ask the platform for a current token (a send); false only reads what is held (a status)
     * @return array<string,string>
     */
    public static function effective(TrackingDestination $destination, bool $fresh = false): array
    {
        $own = array_filter((array) $destination->credentials, 'filled');
        $derived = [];

        foreach (self::derivedKeys($destination) as $key) {
            $connection = self::connection($destination);
            $value = $fresh ? app(AdOAuth::class)->accessToken($connection) : $connection?->credential($key);

            if (filled($value)) {
                $derived[$key] = (string) $value;
            }
        }

        return $own + $derived;
    }

    private static function connection(TrackingDestination $destination): ?AdConnection
    {
        if (! isset(self::DERIVABLE[$destination->kind])) {
            return null;
        }

        return AdConnection::query()->withoutGlobalScopes()
            ->where('tenant_id', $destination->tenant_id)->where('platform', $destination->kind)
            ->where('is_active', true)->get()
            ->first(fn (AdConnection $c) => $c->setting('via') === 'oauth' || filled($c->credential('access_token')));
    }
}
