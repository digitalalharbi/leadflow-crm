<?php

namespace App\Domain\Campaigns;

use App\Domain\Notifications\ImportantAlerts;
use App\Models\AdConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Keeping an approved ad account usable without anybody coming back to it.
 *
 * What each platform really does with a token (read from its own documentation, not assumed):
 *
 *   snapchat   access token about an hour; the refresh token is long-lived and is traded for a new access token.
 *   linkedin   access token 60 days; a refresh token (365 days, not extended by refreshing) comes only to apps in
 *              LinkedIn's Marketing Developer Platform. Without one the grant simply ends and only approving again helps.
 *   tiktok     the advertiser access token is long-lived and has no refresh grant: nothing to renew.
 *
 * A refresh is done ahead of expiry, on a schedule, so a sync never meets a dead token. A platform that refuses the
 * refresh token itself (revoked, expired, changed password) flags the connection `needs_reconnect` and tells the admins
 * once a day; a platform that is only slow or down is retried later and flags nothing.
 */
class AdTokenLifecycle
{
    /** platform => [token url, how long before the access token ends to renew it, in seconds] */
    private const REFRESHABLE = [
        'snapchat' => ['https://accounts.snapchat.com/login/oauth2/access_token', 600],
        'linkedin' => ['https://www.linkedin.com/oauth/v2/accessToken', 7 * 86400],
    ];

    public const OK = 'ok';

    public const REFUSED = 'refused';

    public const UNAVAILABLE = 'unavailable';

    public const SKIPPED = 'skipped';

    public static function refreshable(string $platform): bool
    {
        return isset(self::REFRESHABLE[$platform]);
    }

    /** Whether this connection holds a refresh token and its access token is ending (or has no known end yet). */
    public function due(AdConnection $connection): bool
    {
        if (! $connection->exists || ! self::refreshable($connection->platform) || ! $connection->is_active
            || $connection->setting('via') !== 'oauth' || blank($connection->credential('refresh_token'))) {
            return false;
        }

        $ends = $connection->setting('access_expires_at') ?? ($connection->platform === 'linkedin' ? null : null);

        // Snapchat's access token is never kept without an end: a connection from before this existed is renewed once.
        if ($ends === null) {
            return $connection->platform === 'snapchat' || blank($connection->credential('access_token'));
        }

        return now()->addSeconds(self::REFRESHABLE[$connection->platform][1])->greaterThan($ends);
    }

    /** A token that works now: renewed first when it is about to end. Null when there is none to give. */
    public function accessToken(AdConnection $connection): ?string
    {
        if ($this->due($connection) && $connection->setting('needs_reconnect') !== true) {
            $this->refresh($connection);
            $connection = $connection->exists ? ($connection->fresh() ?? $connection) : $connection;
        }

        return $connection->credential('access_token');
    }

    /** @return self::OK|self::REFUSED|self::UNAVAILABLE|self::SKIPPED */
    public function refresh(AdConnection $connection): string
    {
        if (! $connection->exists || ! self::refreshable($connection->platform)) {
            return self::SKIPPED;
        }

        // Two workers renewing at once would each spend a refresh token that may rotate.
        $lock = Cache::lock('ad-refresh:'.$connection->id, 30);

        if (! $lock->get()) {
            return self::SKIPPED;
        }

        try {
            return $this->run($connection->fresh() ?? $connection);
        } finally {
            $lock->release();
        }
    }

    private function run(AdConnection $connection): string
    {
        [$url] = self::REFRESHABLE[$connection->platform];
        $refresh = $connection->credential('refresh_token');
        $id = $connection->credential('client_id');
        $secret = $connection->credential('client_secret');

        if (blank($refresh) || blank($id) || blank($secret)) {
            // The platform's own app (or this approval's refresh token) is gone: a person has to act.
            return $this->refused($connection, blank($refresh) ? 'no_refresh_token' : 'app_not_configured');
        }

        try {
            $reply = Http::asForm()->acceptJson()->timeout(20)->post($url, [
                'grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $id, 'client_secret' => $secret,
            ]);
        } catch (\Throwable $e) {
            // Never the message or body: a token reply carries a token.
            Log::warning('ad_token_refresh_unreachable', ['platform' => $connection->platform, 'error' => $e::class]);

            return $this->unavailable($connection);
        }

        if ($reply->failed()) {
            // 400 and 401 are the platform saying this grant is finished; anything else (429, 5xx) is worth another try.
            return in_array($reply->status(), [400, 401], true)
                ? $this->refused($connection, 'refresh_refused')
                : $this->unavailable($connection);
        }

        $access = $reply->json('access_token');

        if (! is_string($access) || $access === '') {
            return $this->unavailable($connection);
        }

        $credentials = array_merge((array) $connection->credentials, ['access_token' => $access]);

        // A refresh token that rotates must replace the old one, or the next renewal presents a dead one.
        if (is_string($rotated = $reply->json('refresh_token')) && $rotated !== '') {
            $credentials['refresh_token'] = $rotated;
        }

        $config = array_diff_key((array) $connection->config, ['needs_reconnect' => true, 'reconnect_reason' => true]);
        $config['renewed_at'] = now()->toIso8601String();
        $lasts = (int) $reply->json('expires_in');

        if ($lasts > 0) {
            $config['access_expires_at'] = now()->addSeconds($lasts)->toIso8601String();
        }

        $connection->forceFill(['credentials' => $credentials, 'config' => $config, 'last_error' => null])->save();

        return self::OK;
    }

    private function refused(AdConnection $connection, string $reason): string
    {
        $connection->forceFill([
            'config' => array_merge((array) $connection->config, ['needs_reconnect' => true, 'reconnect_reason' => $reason]),
            'last_error' => 'reconnect_needed:'.$reason,
        ])->save();

        ImportantAlerts::integrationFailure((int) $connection->tenant_id, 'provider_disconnected', 'ads:'.$connection->id, [
            'provider_name' => ucfirst(str_replace('_', ' ', $connection->platform)),
        ]);

        return self::REFUSED;
    }

    private function unavailable(AdConnection $connection): string
    {
        $connection->forceFill(['last_error' => 'refresh_unavailable'])->save();

        return self::UNAVAILABLE;
    }
}
