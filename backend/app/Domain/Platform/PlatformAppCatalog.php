<?php

namespace App\Domain\Platform;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Integrations\MetaOAuth;
use App\Domain\Sheets\GoogleOAuth;

/**
 * One entry per provider whose app the platform owner registers once: what the owner must do on the provider's side,
 * which keys go in the console, and which addresses the provider must be told.
 *
 * The checklist is written from the providers' own documentation, read on 2026-12-23. A line whose fact the
 * documentation page did not state is flagged `verify` and the screen says "verify with provider" instead of a guess.
 * Checklist lines are keys into the translations (`platformAdmin.apps.lines.<key>`), so the facts live in one place and
 * the wording stays Saudi Arabic and English together.
 *
 * Nothing here holds a value: keys are names, and the addresses are derived from the app's configured URL.
 */
class PlatformAppCatalog
{
    /** Checklist kinds, which the screen draws as one small icon each. */
    public const KINDS = ['app', 'scopes', 'review', 'testmode', 'quota', 'lifetime', 'redirect', 'access'];

    /**
     * provider => the console group it lives in, the settings keys (id, secret, extras), and the checklist.
     *
     * `owner` lists the one-time actions on the provider's side, each a translation key.
     * `testable` is false where the provider offers no call that proves an app without a person approving.
     *
     * @var array<string, array<string, mixed>>
     */
    private const PROVIDERS = [
        'meta' => [
            'group' => 'meta', 'mark' => 'meta', 'testable' => true,
            'review' => 'meta.review_status',
            'id' => 'meta.app_id', 'secret' => 'meta.app_secret', 'extras' => ['meta.verify_token'],
            'lines' => [
                ['app', 'meta_app'], ['scopes', 'meta_scopes'], ['scopes', 'meta_scopes_ours', true], ['review', 'meta_review'],
                ['review', 'meta_leads_review'], ['testmode', 'meta_devmode'], ['quota', 'meta_quota'], ['lifetime', 'meta_token', true],
            ],
            'owner' => ['meta_create', 'meta_redirect', 'meta_webhook', 'meta_review_submit'],
        ],
        'tiktok' => [
            'group' => 'tiktok', 'mark' => 'tiktok', 'testable' => false,
            'review' => 'tiktok.review_status',
            'id' => 'tiktok.app_id', 'secret' => 'tiktok.app_secret', 'extras' => [],
            'lines' => [
                ['app', 'tiktok_app'], ['redirect', 'tiktok_redirect', true], ['review', 'tiktok_review', true], ['quota', 'tiktok_quota', true], ['lifetime', 'tiktok_token', true],
            ],
            'owner' => ['tiktok_create', 'tiktok_redirect_set', 'tiktok_review_submit'],
        ],
        'snapchat' => [
            'group' => 'snapchat', 'mark' => 'snapchat', 'testable' => true,
            'review' => 'snapchat.review_status',
            'id' => 'snapchat.client_id', 'secret' => 'snapchat.client_secret', 'extras' => [],
            'lines' => [
                ['app', 'snap_app'], ['redirect', 'snap_redirect'], ['scopes', 'snap_scopes'], ['lifetime', 'snap_tokens'], ['review', 'snap_review', true], ['quota', 'snap_quota', true],
            ],
            'owner' => ['snap_create', 'snap_save_secret'],
        ],
        'linkedin' => [
            'group' => 'linkedin', 'mark' => 'linkedin', 'testable' => true,
            'review' => 'linkedin.review_status',
            'id' => 'linkedin.client_id', 'secret' => 'linkedin.client_secret', 'extras' => [],
            'lines' => [
                ['access', 'li_program'], ['scopes', 'li_scopes'], ['scopes', 'li_roles'], ['quota', 'li_devtier'], ['review', 'li_standard', true], ['lifetime', 'li_token', true],
            ],
            'owner' => ['li_create', 'li_program_request', 'li_redirect_set'],
        ],
        'google_ads' => [
            'group' => 'google', 'mark' => 'google', 'testable' => true,
            'review' => 'google_ads.review_status',
            'id' => 'google_ads.client_id', 'secret' => 'google_ads.client_secret', 'extras' => ['google_ads.developer_token'],
            'lines' => [
                ['app', 'gads_client', true], ['scopes', 'gads_scope'], ['access', 'gads_token'], ['quota', 'gads_explorer'], ['review', 'gads_basic'], ['review', 'gads_standard'], ['testmode', 'gads_testing', true],
            ],
            'owner' => ['gads_client_create', 'gads_redirect_set', 'gads_token_apply'],
        ],
        'google_sheets' => [
            'group' => 'google', 'mark' => 'google', 'testable' => true,
            'id' => 'google_sheets.client_id', 'secret' => 'google_sheets.client_secret', 'extras' => ['google_sheets.picker_api_key', 'google_sheets.project_number'],
            'lines' => [
                ['app', 'sheets_client', true], ['scopes', 'sheets_scope', true], ['testmode', 'sheets_testing', true],
            ],
            'owner' => ['sheets_client_create', 'sheets_redirect_set'],
        ],
        // X: the app's consumer pair is the platform's (OAuth 1.0a); each workspace approves to mint its own access pair.
        'x' => [
            'group' => 'x', 'mark' => 'x', 'testable' => false,
            'review' => 'x.review_status',
            'id' => 'x.consumer_key', 'secret' => 'x.consumer_secret', 'extras' => [],
            'lines' => [
                ['access', 'x_devaccount'], ['access', 'x_form'], ['app', 'x_tiers'], ['redirect', 'x_callback'], ['lifetime', 'x_keys'], ['review', 'x_timeline', true],
            ],
            'owner' => ['x_create', 'x_callback_set'],
        ],
        'gmail' => [
            'group' => 'mailbox', 'mark' => 'gmail', 'testable' => true,
            'review' => 'mailbox.google_review_status',
            'id' => 'mailbox.google_client_id', 'secret' => 'mailbox.google_client_secret', 'extras' => [],
            'lines' => [
                ['app', 'gmail_client', true], ['scopes', 'gmail_scopes'], ['review', 'gmail_verify'], ['review', 'gmail_casa'], ['testmode', 'gmail_testing'], ['review', 'gmail_testing_limits', true],
            ],
            'owner' => ['gmail_client_create', 'gmail_redirect_set', 'gmail_verify_submit'],
        ],
        'outlook' => [
            'group' => 'mailbox', 'mark' => 'outlook', 'testable' => true,
            'id' => 'mailbox.microsoft_client_id', 'secret' => 'mailbox.microsoft_client_secret', 'extras' => ['mailbox.microsoft_tenant'],
            'lines' => [
                ['app', 'outlook_app', true], ['scopes', 'outlook_scopes'], ['access', 'outlook_consent', true], ['redirect', 'outlook_redirect', true], ['lifetime', 'outlook_secret', true],
            ],
            'owner' => ['outlook_app_create', 'outlook_redirect_set', 'outlook_secret_save'],
        ],
    ];

    /** @return list<string> */
    public static function providers(): array
    {
        return array_keys(self::PROVIDERS);
    }

    public static function has(string $provider): bool
    {
        return isset(self::PROVIDERS[$provider]);
    }

    /** The console settings group a provider's keys live in. */
    public static function group(string $provider): ?string
    {
        return self::PROVIDERS[$provider]['group'] ?? null;
    }

    public static function testable(string $provider): bool
    {
        return (bool) (self::PROVIDERS[$provider]['testable'] ?? false);
    }

    /** The keys a provider cannot work without: its id and secret, plus Google Ads' developer token. */
    public static function required(string $provider): array
    {
        $p = self::PROVIDERS[$provider];
        $keys = array_values(array_filter([$p['id'], $p['secret']]));

        return $provider === 'google_ads' ? [...$keys, 'google_ads.developer_token'] : $keys;
    }

    /** @return list<string> every settings key shown for a provider, in screen order */
    public static function keys(string $provider): array
    {
        $p = self::PROVIDERS[$provider];

        return array_values(array_filter([$p['id'], $p['secret'], ...$p['extras']], fn ($k) => $k && PlatformSettings::known($k)));
    }

    /**
     * @return array<string, list<string>> label => addresses the provider's console must be told about
     */
    public static function addresses(string $provider): array
    {
        $base = rtrim((string) config('integrations.app_url'), '/');
        $ads = app(AdOAuth::class);

        return match ($provider) {
            'meta' => [
                'redirect' => [app(MetaOAuth::class)->redirectUri(), $ads->redirectUri('meta')],
                'webhook' => [$base.'/api/v1/integrations/meta/webhook'],
                'deauthorize' => [$base.'/api/v1/integrations/meta/deauthorize'],
                'deletion' => [$base.'/api/v1/integrations/meta/data-deletion'],
            ],
            'tiktok', 'snapchat', 'linkedin', 'x' => ['redirect' => [$ads->redirectUri($provider)]],
            'google_ads' => ['redirect' => [$ads->redirectUri('google_ads')]],
            'google_sheets' => ['redirect' => [app(GoogleOAuth::class)->redirectUri()]],
            'gmail', 'outlook' => ['redirect' => [$base."/api/v1/oauth/mailbox/{$provider}/callback"]],
            default => [],
        };
    }

    /**
     * @return list<array{kind:string,key:string,verify:bool}>
     */
    public static function checklist(string $provider): array
    {
        return array_map(fn (array $l) => ['kind' => $l[0], 'key' => $l[1], 'verify' => (bool) ($l[2] ?? false)], self::PROVIDERS[$provider]['lines']);
    }

    /** @return list<string> the one-time actions on the provider's side, as translation keys */
    public static function ownerActions(string $provider): array
    {
        return self::PROVIDERS[$provider]['owner'];
    }

    /** The setting that records where the provider's own review stands; `null` for an app that needs none. */
    public static function reviewKey(string $provider): ?string
    {
        return self::PROVIDERS[$provider]['review'] ?? null;
    }

    /** The console key holding the app's id: replacing it hands the app to a different client, which ends every grant made under the old one. */
    public static function idKey(string $provider): ?string
    {
        return self::PROVIDERS[$provider]['id'] ?? null;
    }

    /**
     * Where a provider's app stands, from what the console holds: no keys, keys waiting for the provider's review, or ready.
     * The workspace reads the same word, so "why it did not work at company X" has one answer.
     *
     * @param  array<string, array<string, mixed>>  $byKey  PlatformSettings::describe(), keyed by setting
     * @return 'missing'|'awaiting_review'|'ready'|'per_workspace'
     */
    public static function state(string $provider, array $byKey): string
    {
        if (self::PROVIDERS[$provider]['id'] === null) {
            return 'per_workspace';
        }

        foreach (self::required($provider) as $key) {
            if (! ($byKey[$key]['configured'] ?? false)) {
                return 'missing';
            }
        }

        $review = self::reviewKey($provider);

        return $review === null || ($byKey[$review]['value'] ?? null) === 'approved' ? 'ready' : 'awaiting_review';
    }

    /**
     * The same word as `state()`, from what the app is configured with right now (console or server), for a workspace's
     * screens: they need the word and nothing else, and never the console's list of settings.
     *
     * @return 'missing'|'awaiting_review'|'ready'|'per_workspace'
     */
    public static function liveState(string $provider): string
    {
        if (! self::has($provider)) {
            return 'per_workspace';
        }

        $byKey = [];
        foreach ([...self::required($provider), self::reviewKey($provider)] as $key) {
            if ($key !== null && PlatformSettings::known($key)) {
                $value = config(PlatformSettings::REGISTRY[$key][2][0]);
                $byKey[$key] = ['configured' => filled($value), 'value' => $value];
            }
        }

        return self::state($provider, $byKey);
    }

    public static function mark(string $provider): string
    {
        return self::PROVIDERS[$provider]['mark'];
    }
}
