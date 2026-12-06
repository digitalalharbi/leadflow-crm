<?php

namespace App\Domain\Integrations;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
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
        ];
    }

    /** One workspace has one Meta connection; reconnecting replaces the grant rather than adding a second. */
    public function store(array $grant): Integration
    {
        $connection = Integration::firstOrNew(['provider' => IntegrationProvider::Meta->value]);

        $connection->fill([
            'name' => $connection->name ?: 'Meta',
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'last_error' => null,
        ]);

        $connection->credentials = array_merge($connection->credentials ?? [], array_filter([
            'access_token' => $grant['access_token'],
            'expires_at' => $grant['expires_at'],
        ], fn ($v) => filled($v)));

        $connection->config = array_merge($connection->config ?? [], [
            'meta_user_id' => $grant['user_id'],
            'meta_user_name' => $grant['user_name'],
            'granted_permissions' => $grant['granted'],
        ]);

        $connection->save();

        return $connection;
    }

    /** Hands the grant back to Meta (best effort) and drops our copy. */
    public function revoke(Integration $connection): void
    {
        $token = $connection->credentials['access_token'] ?? null;
        $userId = $connection->config['meta_user_id'] ?? null;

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
        unset($config['meta_user_id'], $config['meta_user_name'], $config['granted_permissions']);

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

            throw new RuntimeException('exchange_failed');
        }

        return (array) $response->json();
    }
}
