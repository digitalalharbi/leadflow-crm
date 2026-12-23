<?php

namespace App\Services\Integrations;

use App\Domain\Campaigns\AdOAuth;
use App\Enums\IntegrationProvider;
use App\Models\AdConnection;
use App\Models\Integration;

/**
 * A lead source set up from an approved ad account holds no token of its own: it borrows the approval's at the moment it
 * is asked, so reconnecting or disconnecting the account is all there is to manage.
 */
class ApprovedCredentials
{
    /** provider => the name its lead adapter reads the account id under */
    public const ACCOUNT_KEY = ['tiktok' => 'advertiser_id', 'snapchat' => 'ad_account_id', 'linkedin' => 'account_id'];

    public const X_KEYS = ['consumer_key', 'consumer_secret', 'access_token', 'access_token_secret'];

    public function __construct(private AdOAuth $oauth) {}

    /** Whether this source borrows an approval's token (so a refused token can be refreshed, not just reported). */
    public function borrows(Integration $integration): bool
    {
        return ($integration->config['via'] ?? null) === 'ads';
    }

    /** Makes the next `resolved()` fetch a fresh token. */
    public function forget(Integration $integration): void
    {
        $platform = $integration->provider instanceof IntegrationProvider ? $integration->provider->value : (string) $integration->provider;
        $connection = AdConnection::query()->where('platform', $platform)->where('is_active', true)->first();

        if ($connection !== null) {
            $this->oauth->forgetToken($connection);
        }
    }

    /** The integration as its adapter should see it: an unsaved copy with the token, or the integration itself. */
    public function resolved(Integration $integration): Integration
    {
        if (($integration->config['via'] ?? null) !== 'ads') {
            return $integration;
        }

        $platform = $integration->provider instanceof IntegrationProvider ? $integration->provider->value : (string) $integration->provider;
        $connection = AdConnection::query()->where('platform', $platform)->where('is_active', true)->first();
        $copy = clone $integration;

        // X signs every call with four keys the workspace holds; there is no single token to borrow.
        if ($platform === 'x') {
            $keys = $connection ? array_map(fn ($k) => $connection->credential($k), array_combine(self::X_KEYS, self::X_KEYS)) : [];
            $copy->credentials = array_filter($keys + ($integration->credentials ?? []), 'filled');

            return $copy;
        }

        $token = $connection ? $this->oauth->accessToken($connection) : null;
        $copy->credentials = array_filter(['access_token' => $token] + ($integration->credentials ?? []), 'filled');

        return $copy;
    }
}
