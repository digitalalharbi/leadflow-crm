<?php

namespace App\Domain\Platform;

use App\Domain\Campaigns\AdOAuth;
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

    /** @return array{code: string, at: string} */
    public function run(string $group): array
    {
        $this->settings->apply();
        $state = $this->settings->completeness()[$group] ?? null;

        if ($state === null) {
            return $this->remember($group, self::UNCHECKED);
        }

        if (! $state['ready']) {
            return $this->remember($group, self::INCOMPLETE);
        }

        try {
            $code = match ($group) {
                'meta' => $this->meta(),
                'google' => $this->tokenEndpoint('https://oauth2.googleapis.com/token', 'google_ads'),
                'snapchat' => $this->tokenEndpoint('https://accounts.snapchat.com/login/oauth2/access_token', 'snapchat'),
                'linkedin' => $this->tokenEndpoint('https://www.linkedin.com/oauth/v2/accessToken', 'linkedin'),
                default => self::UNCHECKED, // TikTok offers no call that proves an app without a person's approval.
            };
        } catch (Throwable) {
            $code = self::UNREACHABLE;
        }

        return $this->remember($group, $code);
    }

    /** The last result for each group, as it was remembered; none until a check has been run. */
    public function last(string $group): ?array
    {
        return Cache::get($this->cacheKey($group));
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

    private function tokenEndpoint(string $url, string $platform): string
    {
        $id = config("integrations.{$platform}.client_id");
        $secret = config("integrations.{$platform}.client_secret");

        $reply = Http::asForm()->acceptJson()->timeout(15)->post($url, [
            'grant_type' => 'authorization_code', 'code' => 'mohtam-app-check', 'redirect_uri' => $this->oauth->redirectUri($platform),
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
