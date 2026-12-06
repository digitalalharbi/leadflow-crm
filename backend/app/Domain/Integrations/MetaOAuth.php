<?php

namespace App\Domain\Integrations;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Connecting a workspace's Meta (Facebook) account, and the two callbacks Meta
 * itself makes: deauthorise and data deletion.
 *
 * The grant is a long-lived user token. The webhook and the lead provider keep
 * working exactly as before — they read `credentials.access_token` — so this
 * only changes how a workspace obtains one: a consent screen instead of pasting.
 *
 * What is stored where: the token is a credential (encrypted by the model cast);
 * Meta's own user id and the permissions granted are not secrets and live in
 * `config`, because the two Meta callbacks identify a person by that id alone
 * and must be able to find the connection without decrypting anything.
 */
class MetaOAuth
{
    /** What the product asks for, and all of it is required for leads to flow. */
    public const SCOPES = [
        'leads_retrieval',
        'pages_manage_ads',
        'pages_show_list',
        'pages_read_engagement',
        'pages_manage_metadata',
        'ads_management',
    ];

    public function configured(): bool
    {
        return filled(config('integrations.meta.app_id')) && filled(config('integrations.meta.app_secret'));
    }

    public function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').'/oauth/meta/callback';
    }

    private function graph(string $path = ''): string
    {
        return 'https://graph.facebook.com/'.config('integrations.meta.graph_version', 'v21.0').$path;
    }

    public function authorizeUrl(string $state): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Meta is not configured on this platform.');
        }

        return 'https://www.facebook.com/'.config('integrations.meta.graph_version', 'v21.0').'/dialog/oauth?'.http_build_query([
            'client_id' => config('integrations.meta.app_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(',', self::SCOPES),
            'state' => $state,
        ]);
    }

    /**
     * Exchanges the one-time code for a long-lived token, and learns who it belongs to.
     *
     * @return array{access_token:string, expires_at:?string, user_id:string, user_name:?string, granted:array<int,string>}
     *
     * @throws RuntimeException with a reason a person can act on
     */
    public function exchange(string $code): array
    {
        $short = $this->get('/oauth/access_token', [
            'client_id' => config('integrations.meta.app_id'),
            'client_secret' => config('integrations.meta.app_secret'),
            'redirect_uri' => $this->redirectUri(),
            'code' => $code,
        ], 'exchange');

        if (blank($short['access_token'] ?? null)) {
            throw new RuntimeException('no_access_token');
        }

        // A short-lived token lasts an hour or two; a lead sync that dies at lunchtime is not a connection.
        $long = $this->get('/oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('integrations.meta.app_id'),
            'client_secret' => config('integrations.meta.app_secret'),
            'fb_exchange_token' => $short['access_token'],
        ], 'extend');

        $token = $long['access_token'] ?? null;

        if (blank($token)) {
            throw new RuntimeException('no_access_token');
        }

        $me = $this->get('/me', ['fields' => 'id,name'], 'profile', $token);

        if (blank($me['id'] ?? null)) {
            throw new RuntimeException('no_user');
        }

        $permissions = $this->get('/me/permissions', [], 'permissions', $token);
        $granted = collect($permissions['data'] ?? [])
            ->where('status', 'granted')->pluck('permission')->values()->all();

        /*
         * Refused rather than stored when something is missing.
         *
         * Meta lets the person untick permissions on the consent screen. A grant
         * without `leads_retrieval` looks connected and then returns nothing —
         * the failure that costs a week to notice. A reason now is cheaper.
         */
        if (array_diff(self::SCOPES, $granted) !== []) {
            throw new RuntimeException('missing_permissions');
        }

        return [
            'access_token' => $token,
            'expires_at' => isset($long['expires_in']) ? now()->addSeconds((int) $long['expires_in'])->toIso8601String() : null,
            'user_id' => (string) $me['id'],
            'user_name' => $me['name'] ?? null,
            'granted' => $granted,
            'pages' => $this->pages($token),
        ];
    }

    /**
     * The Pages this person administers, each with its own access token.
     *
     * A Page token derived from a long-lived user token does not expire, and it is the credential
     * Meta expects when a lead is read after a leadgen notification — so these are kept, encrypted,
     * beside the user token.
     *
     * @return array<int, array{id:string, name:?string, access_token:string}>
     */
    public function pages(string $userToken): array
    {
        $rows = $this->get('/me/accounts', ['fields' => 'id,name,access_token', 'limit' => 100], 'pages', $userToken);

        return collect($rows['data'] ?? [])
            ->filter(fn ($p) => filled($p['id'] ?? null) && filled($p['access_token'] ?? null))
            ->map(fn ($p) => ['id' => (string) $p['id'], 'name' => $p['name'] ?? null, 'access_token' => $p['access_token']])
            ->values()->all();
    }

    /**
     * One workspace has one Meta connection; reconnecting replaces the grant rather than adding a second.
     *
     * A Page belongs to exactly one workspace. Meta sends every Page's leads to one callback for the
     * whole app, so the Page id is the only thing that says whose lead it is — and if two workspaces
     * could hold the same Page, a lead would have no single owner. The first workspace to connect a
     * Page keeps it; a later one is told the Page was not claimed rather than quietly sharing it.
     */
    public function store(array $grant): Integration
    {
        $connection = Integration::firstOrNew(['provider' => IntegrationProvider::Meta->value]);
        $tenantId = $connection->tenant_id ?? app(TenantContext::class)->id();

        $claimed = [];
        $unclaimed = [];

        foreach ($grant['pages'] ?? [] as $page) {
            $heldElsewhere = Integration::withoutGlobalScopes()
                ->where('provider', IntegrationProvider::Meta->value)
                ->where('tenant_id', '!=', $tenantId)
                ->whereRaw("config->'page_ids' @> ?::jsonb", [json_encode([$page['id']])])
                ->exists();

            $heldElsewhere ? $unclaimed[] = $page : $claimed[] = $page;
        }

        $connection->fill([
            'name' => $connection->name ?: 'Meta',
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'last_error' => null,
        ]);

        $connection->credentials = array_merge($connection->credentials ?? [], array_filter([
            'access_token' => $grant['access_token'],
            'expires_at' => $grant['expires_at'],
        ], fn ($v) => filled($v)), [
            'page_tokens' => collect($claimed)->mapWithKeys(fn ($p) => [$p['id'] => $p['access_token']])->all(),
        ]);

        // Subscribing is what makes Meta start sending a Page's leads here at all.
        $unsubscribed = collect($claimed)->reject(fn ($p) => $this->subscribe($p['id'], $p['access_token']))->pluck('id')->values()->all();

        $connection->config = array_merge($connection->config ?? [], [
            'meta_user_id' => $grant['user_id'],
            'meta_user_name' => $grant['user_name'],
            'granted_permissions' => $grant['granted'],
            'page_ids' => collect($claimed)->pluck('id')->all(),
            'pages' => collect($claimed)->map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']])->all(),
            'unclaimed_page_ids' => collect($unclaimed)->pluck('id')->all(),
            'unsubscribed_page_ids' => $unsubscribed,
        ]);

        $connection->save();

        return $connection;
    }

    /** Asks Meta to send this Page's lead notifications to the app's callback. */
    private function subscribe(string $pageId, string $pageToken): bool
    {
        try {
            $response = Http::timeout(15)->withToken($pageToken)
                ->asForm()->post($this->graph("/{$pageId}/subscribed_apps"), ['subscribed_fields' => 'leadgen']);

            return $response->successful() && $response->json('success') === true;
        } catch (\Throwable $e) {
            Log::warning('meta.subscribe_failed', ['exception' => $e::class]);

            return false;
        }
    }

    /** Hands the grant back to Meta (best effort) and drops our copy. */
    public function revoke(Integration $connection): void
    {
        $token = $connection->credentials['access_token'] ?? null;
        $userId = $connection->config['meta_user_id'] ?? null;

        foreach ($connection->credentials['page_tokens'] ?? [] as $pageId => $pageToken) {
            try {
                Http::timeout(10)->withToken($pageToken)->delete($this->graph("/{$pageId}/subscribed_apps"));
            } catch (\Throwable $e) {
                Log::info('meta.unsubscribe_failed', ['exception' => $e::class]);
            }
        }

        if (filled($token) && filled($userId)) {
            try {
                Http::timeout(10)->withToken($token)->delete($this->graph("/{$userId}/permissions"));
            } catch (\Throwable $e) {
                Log::info('meta.revoke_failed', ['exception' => $e::class]);
            }
        }

        $this->forget($connection);
    }

    /** Removes everything we hold that came from Meta about the person: the token and who they are. */
    public function forget(Integration $connection): void
    {
        $config = $connection->config ?? [];
        unset(
            $config['meta_user_id'], $config['meta_user_name'], $config['granted_permissions'],
            $config['page_ids'], $config['pages'], $config['unclaimed_page_ids'], $config['unsubscribed_page_ids'],
        );

        $connection->forceFill([
            'credentials' => [],
            'config' => $config,
            'status' => Integration::NOT_CONNECTED,
            'last_error' => null,
        ])->save();
    }

    /**
     * Verifies the `signed_request` Meta posts to the deauthorise and data-deletion callbacks.
     *
     * Anyone on the internet can POST to those URLs, so nothing in the body is
     * believed until the HMAC over it, keyed with the app secret, checks out.
     *
     * @return array{user_id:string}|null null for anything that does not verify
     */
    public function parseSignedRequest(string $signed): ?array
    {
        $secret = config('integrations.meta.app_secret');

        if (blank($secret) || substr_count($signed, '.') !== 1) {
            return null;
        }

        [$signature, $payload] = explode('.', $signed, 2);

        $given = $this->base64UrlDecode($signature);
        $expected = hash_hmac('sha256', $payload, (string) $secret, true);

        if ($given === null || ! hash_equals($expected, $given)) {
            return null;
        }

        $json = $this->base64UrlDecode($payload);
        $data = $json === null ? null : json_decode($json, true);

        if (! is_array($data) || strtoupper((string) ($data['algorithm'] ?? '')) !== 'HMAC-SHA256' || blank($data['user_id'] ?? null)) {
            return null;
        }

        return ['user_id' => (string) $data['user_id']];
    }

    /**
     * Verifies a leadgen delivery: Meta signs the raw body with the app secret and sends it as
     * `X-Hub-Signature-256: sha256=<hex>`. Anyone can POST to the callback; only Meta can sign.
     */
    public function verifyDelivery(string $rawBody, ?string $header): bool
    {
        $secret = config('integrations.meta.app_secret');

        if (blank($secret) || blank($header) || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, (string) $secret), substr($header, 7));
    }

    /** Reads one lead by the id a notification carried. */
    public function lead(string $leadgenId, string $pageToken): array
    {
        return $this->get('/'.$leadgenId, [
            'fields' => 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,platform,is_organic',
        ], 'lead', $pageToken);
    }

    private function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }

    /** @return array<string,mixed> */
    private function get(string $path, array $query, string $step, ?string $token = null): array
    {
        try {
            $request = Http::timeout(15);
            $response = ($token ? $request->withToken($token) : $request)->get($this->graph($path), $query);
        } catch (\Throwable $e) {
            // Never the body: a token response carries a token.
            Log::warning("meta.{$step}_transport_failed", ['exception' => $e::class]);

            throw new RuntimeException('unreachable');
        }

        if ($response->failed()) {
            Log::warning("meta.{$step}_refused", [
                'status' => $response->status(),
                'code' => $response->json('error.code'),
            ]);

            // The Graph error code rides along: 190 means the token itself is dead, which is a different job to fix.
            throw new RuntimeException('exchange_failed', (int) $response->json('error.code'));
        }

        return (array) $response->json();
    }
}
