<?php

namespace App\Domain\Platform;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Sheets\GoogleOAuth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks a platform whether the app id and secret saved in the console are the ones it issued, without touching any
 * customer, account or lead: a token request with a code that cannot be real answers "unknown client" for a wrong app
 * and "bad code" for a right one. A platform that gives no such answer is reported as unchecked, never as fine.
 *
 * Only a code word comes back and is remembered: a platform's reply can echo the secret, so it is never kept or shown.
 */
class PlatformAppCheck
{
    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const INCOMPLETE = 'incomplete';

    public const UNCHECKED = 'unchecked';

    public const UNREACHABLE = 'unreachable';

    private const REMEMBER_DAYS = 30;

    public function __construct(private PlatformSettings $settings, private AdOAuth $oauth) {}

    /** The console groups that hold more than one provider's app: the check is per provider, the route is per group. */
    private const GROUP_PROVIDER = ['google' => 'google_ads'];

    /** @return array{code: string, at: string} */
    public function run(string $group): array
    {
        return $this->runProvider(self::GROUP_PROVIDER[$group] ?? $group);
    }

    /** @return array{code: string, at: string} */
    public function runProvider(string $provider): array
    {
        $this->settings->apply();

        if (! PlatformAppCatalog::has($provider)) {
            return $this->remember($provider, self::UNCHECKED);
        }

        $byKey = collect($this->settings->describe())->keyBy('key');

        if (array_filter(PlatformAppCatalog::required($provider), fn (string $k) => ! ($byKey[$k]['configured'] ?? false))) {
            return $this->remember($provider, self::INCOMPLETE);
        }

        try {
            $code = match ($provider) {
                'meta' => $this->meta(),
                'google_ads' => $this->tokenEndpoint('https://oauth2.googleapis.com/token', config('integrations.google_ads.client_id'), config('integrations.google_ads.client_secret'), $this->oauth->redirectUri('google_ads')),
                'google_sheets' => $this->tokenEndpoint('https://oauth2.googleapis.com/token', config('integrations.google_sheets.client_id'), config('integrations.google_sheets.client_secret'), app(GoogleOAuth::class)->redirectUri()),
                'snapchat' => $this->tokenEndpoint('https://accounts.snapchat.com/login/oauth2/access_token', config('integrations.snapchat.client_id'), config('integrations.snapchat.client_secret'), $this->oauth->redirectUri('snapchat')),
                'linkedin' => $this->tokenEndpoint('https://www.linkedin.com/oauth/v2/accessToken', config('integrations.linkedin.client_id'), config('integrations.linkedin.client_secret'), $this->oauth->redirectUri('linkedin')),
                'gmail' => $this->tokenEndpoint('https://oauth2.googleapis.com/token', config('integrations.mailbox_google.client_id'), config('integrations.mailbox_google.client_secret'), PlatformAppCatalog::addresses('gmail')['redirect'][0]),
                'outlook' => $this->tokenEndpoint(
                    'https://login.microsoftonline.com/'.rawurlencode((string) (config('integrations.mailbox_microsoft.tenant') ?: 'common')).'/oauth2/v2.0/token',
                    config('integrations.mailbox_microsoft.client_id'), config('integrations.mailbox_microsoft.client_secret'), PlatformAppCatalog::addresses('outlook')['redirect'][0],
                ),
                // TikTok offers no call that proves an app without a person's approval; X has no app of the platform's.
                default => self::UNCHECKED,
            };
        } catch (Throwable) {
            $code = self::UNREACHABLE;
        }

        return $this->remember($provider, $code);
    }

    /** The last result for a group or a provider, as it was remembered; none until a check has been run. */
    public function last(string $group): ?array
    {
        return Cache::get($this->cacheKey(self::GROUP_PROVIDER[$group] ?? $group));
    }

    private function meta(): string
    {
        $reply = Http::acceptJson()->timeout(15)->get('https://graph.facebook.com/oauth/access_token', [
            'client_id' => config('integrations.meta.app_id'),
            'client_secret' => config('integrations.meta.app_secret'),
            'grant_type' => 'client_credentials',
        ]);

        return $reply->successful() && filled($reply->json('access_token')) ? self::ACCEPTED : ($reply->clientError() ? self::REJECTED : self::UNREACHABLE);
    }

    /** A token request with a code that cannot be real: a wrong app answers "unknown client", a right one "bad code". */
    private function tokenEndpoint(string $url, ?string $id, ?string $secret, string $redirect): string
    {
        $reply = Http::asForm()->acceptJson()->timeout(15)->post($url, [
            'grant_type' => 'authorization_code', 'code' => 'mohtam-app-check', 'redirect_uri' => $redirect,
            'client_id' => $id, 'client_secret' => $secret,
        ]);

        if ($reply->serverError()) {
            return self::UNREACHABLE;
        }

        return match ($reply->json('error')) {
            'invalid_client', 'unauthorized_client' => self::REJECTED,
            'invalid_grant', 'invalid_request' => self::ACCEPTED,
            default => self::UNCHECKED,
        };
    }

    /** @return array{code: string, at: string} */
    private function remember(string $group, string $code): array
    {
        $result = ['code' => $code, 'at' => now()->toIso8601String()];
        Cache::put($this->cacheKey($group), $result, now()->addDays(self::REMEMBER_DAYS));

        return $result;
    }

    private function cacheKey(string $group): string
    {
        return 'platform-app-check:'.$group;
    }
}
