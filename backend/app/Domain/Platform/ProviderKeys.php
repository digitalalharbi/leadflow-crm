<?php

namespace App\Domain\Platform;

use App\Domain\Campaigns\AdOAuth;
use App\Models\AdConnection;

/**
 * Who may type a provider's keys.
 *
 * For every ad platform that has an OAuth app, and for Google Sheets, nobody in a workspace: the platform's app is the
 * platform owner's (the console), and a workspace connects by approving. What a workspace already holds from before
 * stays encrypted and keeps working until it reconnects, so a connection that works today is never cut for a rule.
 * Keys that Mohtam itself issues (API keys, webhook secrets) are a different thing and are not governed here.
 */
final class ProviderKeys
{
    /** Providers whose workspace connection is made by approval, not by typing. */
    public static function approvalOnly(string $provider): bool
    {
        return AdOAuth::supports($provider) || $provider === 'google_sheets';
    }

    /** A connection typed in by hand before approval existed: still working, not yet moved. */
    public static function isLegacyManual(?AdConnection $connection): bool
    {
        return $connection !== null
            && $connection->exists
            && $connection->is_active
            && ($connection->config['via'] ?? null) !== 'oauth'
            && array_filter((array) $connection->credentials, 'filled') !== [];
    }

    /**
     * Whether this workspace may still write keys for the provider by hand: only a platform with no approval flow, or a
     * connection that already holds hand-typed keys (so a working one can be kept alive until it is moved).
     */
    public static function mayTypeKeys(string $provider, ?AdConnection $connection): bool
    {
        return ! self::approvalOnly($provider) || self::isLegacyManual($connection);
    }
}
