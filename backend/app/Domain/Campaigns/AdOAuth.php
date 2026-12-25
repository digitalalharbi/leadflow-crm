<?php

namespace App\Domain\Campaigns;

use App\Domain\Platform\ProviderKeys;
use App\Models\AdConnection;
use App\Support\OAuth1;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Connecting an ad account by approving on the platform itself, so nobody copies a token by hand.
 *
 * The platform's own app (its id and secret) belongs to whoever runs «مهتم» and stays in the server's environment; only
 * the tokens a company's approval produces are stored for that company, encrypted. A platform with no app set up is not
 * offered. X signs with OAuth 1.0a: its consumer pair is the platform's (console) and each workspace approves through the
 * three-legged flow below to get its own access pair.
 */
class AdOAuth
{
    private const GOOGLE_SCOPE = 'https://www.googleapis.com/auth/adwords';

    /** platform => [config key holding the app id, config key holding the app secret] */
    private const APPS = [
        'meta' => ['app_id', 'app_secret'],
        'tiktok' => ['app_id', 'app_secret'],
        'google_ads' => ['client_id', 'client_secret'],
        'snapchat' => ['client_id', 'client_secret'],
        'linkedin' => ['client_id', 'client_secret'],
        'x' => ['consumer_key', 'consumer_secret'],
    ];

    private const X_API = 'https://api.x.com';

    public static function supports(string $platform): bool
    {
        return isset(self::APPS[$platform]);
    }

    public function available(string $platform): bool
    {
        if (! self::supports($platform) || blank($this->app($platform)[0]) || blank($this->app($platform)[1])) {
            return false;
        }

        // Google Ads answers nothing without the developer token beside the OAuth client.
        return $platform !== 'google_ads' || filled(config('integrations.google_ads.developer_token'));
    }

    /**
     * On the address people use, under /api: that path reaches the API behind every proxy this ships with, so a new
     * platform needs no server change.
     */
    public function redirectUri(string $platform): string
    {
        return rtrim((string) config('integrations.app_url'), '/')."/api/v1/oauth/ads/{$platform}/callback";
    }

    /**
     * What the approval asks for, by name; the same list the address above sends. A platform that says nothing about scopes
     * (TikTok's are numbered permissions, X's flow has none) asks for none here, so nothing can be reported missing for it.
     *
     * @return array<int,string>
     */
    public function requiredScopes(string $platform): array
    {
        return match ($platform) {
            'meta' => ['ads_read', 'ads_management', 'leads_retrieval', 'pages_show_list', 'business_management'],
            'google_ads' => [self::GOOGLE_SCOPE],
            'snapchat' => ['snapchat-marketing-api'],
            'linkedin' => array_values(array_filter(['r_ads', 'r_ads_reporting', config('integrations.linkedin.lead_sync') ? 'r_marketing_leadgen_automation' : null])),
            default => [],
        };
    }

    /** @return array<int,string> */
    private function scopeNames(mixed $scope): array
    {
        $names = is_array($scope) ? $scope : preg_split('/[\s,]+/', (string) $scope, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter(array_map('strval', $names ?: []), fn ($n) => $n !== '')));
    }

    public function authorizeUrl(string $platform, string $state): string
    {
        [$id] = $this->app($platform);
        $common = ['client_id' => $id, 'redirect_uri' => $this->redirectUri($platform), 'response_type' => 'code', 'state' => $state];

        return match ($platform) {
            'meta' => 'https://www.facebook.com/'.config('integrations.meta.graph_version').'/dialog/oauth?'.http_build_query($common + ['scope' => 'ads_read,ads_management,leads_retrieval,pages_show_list,business_management']),
            'tiktok' => 'https://business-api.tiktok.com/portal/auth?'.http_build_query(['app_id' => $id, 'redirect_uri' => $this->redirectUri($platform), 'state' => $state]),
            // Offline with a fresh consent: without both, Google gives no refresh token and the sync stops within the hour.
            'google_ads' => 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query($common + ['scope' => self::GOOGLE_SCOPE, 'access_type' => 'offline', 'prompt' => 'consent']),
            'snapchat' => 'https://accounts.snapchat.com/login/oauth2/authorize?'.http_build_query($common + ['scope' => 'snapchat-marketing-api']),
            // X's address needs a request token first (requestXToken); there is no code flow to build here.
            'x' => throw new RuntimeException('x_uses_request_token'),
            'linkedin' => 'https://www.linkedin.com/oauth/v2/authorization?'.http_build_query($common + ['scope' => 'r_ads r_ads_reporting'.(config('integrations.linkedin.lead_sync') ? ' r_marketing_leadgen_automation' : '')]),
        };
    }

    /**
     * X, first leg: a request token for this approval. X has no `state` parameter, so the caller keeps what it needs
     * (who is approving) under the returned token and reads it back when X sends the browser home.
     *
     * @return array{token:string,secret:string,url:string}
     *
     * @throws RuntimeException with a reason code only
     */
    public function requestXToken(): array
    {
        [$key, $secret] = $this->app('x');
        $url = self::X_API.'/oauth/request_token';
        $header = OAuth1::header('POST', $url, [], (string) $key, (string) $secret, '', '', null, null, ['oauth_callback' => $this->redirectUri('x')]);
        $reply = Http::withHeaders(['Authorization' => $header])->timeout(20)->post($url);
        parse_str($reply->body(), $out);

        if (! $reply->successful() || blank($out['oauth_token'] ?? null) || blank($out['oauth_token_secret'] ?? null) || ($out['oauth_callback_confirmed'] ?? '') !== 'true') {
            throw new RuntimeException('exchange_failed');
        }

        return [
            'token' => (string) $out['oauth_token'],
            'secret' => (string) $out['oauth_token_secret'],
            'url' => self::X_API.'/oauth/authorize?'.http_build_query(['oauth_token' => $out['oauth_token']]),
        ];
    }

    /**
     * X, last leg: the access pair a workspace's approval produces, under the names the Ads adapter reads.
     *
     * @return array<string,string>
     *
     * @throws RuntimeException with a reason code only
     */
    public function exchangeX(string $requestToken, string $requestSecret, string $verifier): array
    {
        [$key, $secret] = $this->app('x');
        $url = self::X_API.'/oauth/access_token';
        $header = OAuth1::header('POST', $url, [], (string) $key, (string) $secret, $requestToken, $requestSecret, null, null, ['oauth_verifier' => $verifier]);
        $reply = Http::withHeaders(['Authorization' => $header])->timeout(20)->post($url);
        parse_str($reply->body(), $out);

        if (! $reply->successful() || blank($out['oauth_token'] ?? null) || blank($out['oauth_token_secret'] ?? null)) {
            throw new RuntimeException('exchange_failed');
        }

        // X's tokens do not expire; no end date is invented.
        return ['access_token' => (string) $out['oauth_token'], 'access_token_secret' => (string) $out['oauth_token_secret']];
    }

    /**
     * The tokens for an approval, under the names the platform's adapter reads.
     *
     * @return array<string,string> with `expires_at` when the platform says the access token ends
     *
     * @throws RuntimeException with a reason code only; a platform's reply may carry secrets and is never repeated
     */
    public function exchange(string $platform, string $code): array
    {
        [$id, $secret] = $this->app($platform);
        $redirect = $this->redirectUri($platform);
        $form = ['client_id' => $id, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code'];
        $http = Http::acceptJson()->timeout(30);
        $lasts = 0;
        $granted = null;   // null = the platform did not say; never guessed

        if ($platform === 'meta') {
            $url = 'https://graph.facebook.com/'.config('integrations.meta.graph_version').'/oauth/access_token';
            $short = $http->get($url, ['client_id' => $id, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => $redirect])->json('access_token');
            // The first token lasts an hour; this one about sixty days.
            $long = $short ? $http->get($url, ['grant_type' => 'fb_exchange_token', 'client_id' => $id, 'client_secret' => $secret, 'fb_exchange_token' => $short]) : null;
            $lasts = (int) $long?->json('expires_in');
            $tokens = ['access_token' => $long?->json('access_token')];

            // Meta lets a person untick single permissions in the dialog, so the token's own list is read back (names and status only).
            if (is_string($tokens['access_token']) && $tokens['access_token'] !== '') {
                $permissions = $http->get('https://graph.facebook.com/'.config('integrations.meta.graph_version').'/me/permissions', ['access_token' => $tokens['access_token']]);
                $granted = $permissions->successful() && is_array($permissions->json('data'))
                    ? array_column(array_filter($permissions->json('data'), fn ($row) => ($row['status'] ?? null) === 'granted'), 'permission')
                    : null;
            }
        } elseif ($platform === 'tiktok') {
            $reply = $http->post('https://business-api.tiktok.com/open_api/v1.3/oauth2/access_token/', ['app_id' => $id, 'secret' => $secret, 'auth_code' => $code]);
            $tokens = ['access_token' => $reply->json('data.access_token')];
        } else {
            $url = match ($platform) {
                'google_ads' => 'https://oauth2.googleapis.com/token',
                'snapchat' => 'https://accounts.snapchat.com/login/oauth2/access_token',
                'linkedin' => 'https://www.linkedin.com/oauth/v2/accessToken',
            };
            $reply = $http->asForm()->post($url, $form);
            $tokens = ['access_token' => $reply->json('access_token'), 'refresh_token' => $reply->json('refresh_token')];
            $access = (int) $reply->json('expires_in');
            $granted = $reply->json('scope') !== null ? $this->scopeNames($reply->json('scope')) : null;

            if ($platform === 'snapchat' && $access > 0) {
                $tokens['access_expires_at'] = now()->addSeconds($access)->toIso8601String();
            }

            if ($platform === 'linkedin') {
                // With a refresh token the grant lasts as long as that does; without one it ends with the access token.
                $refreshLasts = (int) $reply->json('refresh_token_expires_in');
                $tokens['access_expires_at'] = $access > 0 ? now()->addSeconds($access)->toIso8601String() : null;
                $lasts = filled($tokens['refresh_token']) && $refreshLasts > 0 ? $refreshLasts : $access;
            }
        }

        $tokens = array_filter($tokens, fn ($t) => is_string($t) && $t !== '');
        $needed = in_array($platform, ['google_ads', 'snapchat'], true) ? 'refresh_token' : 'access_token';

        if (! isset($tokens[$needed])) {
            throw new RuntimeException('exchange_failed');
        }

        // Meta's long-lived token and LinkedIn's end after about sixty days and renew only by approving again.
        if ($lasts) {
            $tokens['expires_at'] = now()->addSeconds($lasts)->toIso8601String();
        }

        if ($granted !== null) {
            $tokens['granted_scopes'] = $this->scopeNames($granted);
        }

        return $tokens;
    }

    /** A token that works now: platforms whose tokens end are renewed ahead of time (see AdTokenLifecycle). */
    public function accessToken(AdConnection $connection): ?string
    {
        return app(AdTokenLifecycle::class)->accessToken($connection);
    }

    /** Drops the kept token so the next ask refreshes it: for a pull the platform refused with 401 mid-window. */
    public function forgetToken(AdConnection $connection): void
    {
        $refresh = $connection->credential('refresh_token');

        if ($connection->platform === 'snapchat' && filled($refresh)) {
            Cache::forget('ad-token:'.$connection->id.':'.md5((string) $refresh));
        }
    }

    public const REVOKED = 'revoked';

    public const REVOKE_FAILED = 'failed';

    /** The platform documents no way for an app to hand a grant back, so the person removes the app on its side. */
    public const REVOKE_UNSUPPORTED = 'unsupported';

    /** A token the person pasted is theirs and may serve other tools: it is dropped here and never revoked. */
    public const REVOKE_NOT_OURS = 'not_ours';

    /**
     * Hands an approved grant back to the platform where its documentation says an app may, so a removed connection is
     * not still authorised there. Google Ads: the revoke endpoint. Meta: removing the app's permissions from the person.
     * Snapchat, LinkedIn and TikTok document no such call for the Marketing/Ads APIs, so nothing is invented for them:
     * the grant simply ends when it expires or the person removes the app from their account on the platform.
     * Best effort; the caller drops its own copy whatever this answers. Never logs a token or a reply body.
     *
     * @return self::REVOKED|self::REVOKE_FAILED|self::REVOKE_UNSUPPORTED|self::REVOKE_NOT_OURS
     */
    public function revoke(AdConnection $connection): string
    {
        if ($connection->setting('via') !== 'oauth') {
            return self::REVOKE_NOT_OURS;
        }

        try {
            if ($connection->platform === 'google_ads') {
                $token = $connection->credential('refresh_token') ?: $connection->credential('access_token');

                return filled($token) && Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $token])->successful()
                    ? self::REVOKED : self::REVOKE_FAILED;
            }

            if ($connection->platform === 'meta') {
                $token = $connection->credential('access_token');

                return filled($token) && Http::timeout(10)->delete('https://graph.facebook.com/'.config('integrations.meta.graph_version').'/me/permissions', ['access_token' => $token])->successful()
                    ? self::REVOKED : self::REVOKE_FAILED;
            }
        } catch (\Throwable $e) {
            Log::info('ad_revoke_failed', ['platform' => $connection->platform, 'exception' => $e::class]);

            return self::REVOKE_FAILED;
        }

        return self::REVOKE_UNSUPPORTED;
    }

    /** Replaces whatever was there: an approval is a new connection, and nothing is proven until it syncs. */
    public function store(string $platform, array $tokens, bool $promote = false): AdConnection
    {
        $connection = AdConnection::query()->firstOrNew(['platform' => $platform]);

        // A working hand-typed connection is not overwritten by an approval: the new tokens wait, and are promoted only
        // after a read with them is shown to lose nothing (ManualConnectionMigration).
        if (! $promote && ProviderKeys::isLegacyManual($connection)) {
            $connection->forceFill([
                'pending_credentials' => $tokens,
                'migration_state' => 'verifying',
                'migration_note' => null,
                'migration_at' => now(),
            ])->save();

            return $connection;
        }

        $meta = array_intersect_key($tokens, ['expires_at' => 1, 'access_expires_at' => 1, 'granted_scopes' => 1]);
        $tokens = array_diff_key($tokens, $meta);
        // A new approval clears an earlier "reconnect" flag along with the old end dates.
        $config = array_filter(['via' => 'oauth', 'renewed_at' => now()->toIso8601String()] + $meta + array_diff_key($connection->config ?? [], ['expires_at' => 1, 'access_expires_at' => 1, 'granted_scopes' => 1, 'needs_reconnect' => 1, 'reconnect_reason' => 1, 'renewed_at' => 1]));
        $connection->fill(['credentials' => $tokens, 'config' => $config, 'mode' => 'live', 'is_active' => true]);
        $connection->forceFill(['last_test_ok_at' => null, 'last_sync_ok_at' => null, 'last_error' => null, 'pending_credentials' => null, 'migration_state' => $promote ? 'done' : null, 'migration_note' => null, 'migration_at' => $promote ? now() : null])->save();

        return $connection;
    }

    /** @return array{0:?string,1:?string} */
    private function app(string $platform): array
    {
        [$id, $secret] = self::APPS[$platform];

        return [config("integrations.{$platform}.{$id}"), config("integrations.{$platform}.{$secret}")];
    }
}
