<?php

namespace App\Domain\Campaigns;

use App\Models\AdConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Connecting an ad account by approving on the platform itself, so nobody copies a token by hand.
 *
 * The platform's own app (its id and secret) belongs to whoever runs «مهتم» and stays in the server's environment; only
 * the tokens a company's approval produces are stored for that company, encrypted. A platform with no app set up is not
 * offered. X signs differently (OAuth 1.0a) and is still set up by hand.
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
    ];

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
            'linkedin' => 'https://www.linkedin.com/oauth/v2/authorization?'.http_build_query($common + ['scope' => 'r_ads r_ads_reporting']),
        };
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

        if ($platform === 'meta') {
            $url = 'https://graph.facebook.com/'.config('integrations.meta.graph_version').'/oauth/access_token';
            $short = $http->get($url, ['client_id' => $id, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => $redirect])->json('access_token');
            // The first token lasts an hour; this one about sixty days.
            $long = $short ? $http->get($url, ['grant_type' => 'fb_exchange_token', 'client_id' => $id, 'client_secret' => $secret, 'fb_exchange_token' => $short]) : null;
            $lasts = (int) $long?->json('expires_in');
            $tokens = ['access_token' => $long?->json('access_token')];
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
            $lasts = $platform === 'linkedin' ? (int) $reply->json('expires_in') : 0;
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

        return $tokens;
    }

    /** A token that works now: platforms whose tokens last minutes are asked for a new one, kept a little while. */
    public function accessToken(AdConnection $connection): ?string
    {
        $refresh = $connection->credential('refresh_token');

        if ($connection->platform !== 'snapchat' || blank($refresh)) {
            return $connection->credential('access_token');
        }

        return Cache::remember('ad-token:'.$connection->id.':'.md5((string) $refresh), 1200, function () use ($connection, $refresh) {
            $reply = Http::asForm()->acceptJson()->timeout(20)->post('https://accounts.snapchat.com/login/oauth2/access_token', [
                'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
                'client_id' => $connection->credential('client_id'), 'client_secret' => $connection->credential('client_secret'),
            ]);

            // A refused refresh leaves the old token, which the platform will then refuse with 401: "reconnect".
            return $reply->json('access_token') ?: $connection->credential('access_token');
        });
    }

    /** Drops the kept token so the next ask refreshes it: for a pull the platform refused with 401 mid-window. */
    public function forgetToken(AdConnection $connection): void
    {
        $refresh = $connection->credential('refresh_token');

        if ($connection->platform === 'snapchat' && filled($refresh)) {
            Cache::forget('ad-token:'.$connection->id.':'.md5((string) $refresh));
        }
    }

    /** Replaces whatever was there: an approval is a new connection, and nothing is proven until it syncs. */
    public function store(string $platform, array $tokens): AdConnection
    {
        $connection = AdConnection::query()->firstOrNew(['platform' => $platform]);
        $expires = $tokens['expires_at'] ?? null;
        unset($tokens['expires_at']);
        $config = array_filter(['via' => 'oauth', 'expires_at' => $expires] + array_diff_key($connection->config ?? [], ['expires_at' => true]));
        $connection->fill(['credentials' => $tokens, 'config' => $config, 'mode' => 'live', 'is_active' => true]);
        $connection->forceFill(['last_test_ok_at' => null, 'last_sync_ok_at' => null, 'last_error' => null])->save();

        return $connection;
    }

    /** @return array{0:?string,1:?string} */
    private function app(string $platform): array
    {
        [$id, $secret] = self::APPS[$platform];

        return [config("integrations.{$platform}.{$id}"), config("integrations.{$platform}.{$secret}")];
    }
}
