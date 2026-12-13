<?php

namespace App\Domain\Mcp;

use App\Domain\Api\ApiKeys;
use App\Models\ApiKey;
use App\Models\OauthClient;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * OAuth 2.1 for assistants (authorisation code with PKCE, public clients).
 *
 * What comes out is an ordinary API key with the MCP's scopes: the same door, limits, audit and "stop" button as any
 * other key. It lasts an hour and is renewed by a refresh token that changes at every use.
 */
class AssistantApproval
{
    public const SCOPES = ['app:read', 'app:write'];

    private const CODE_SECONDS = 300;

    private const ACCESS_MINUTES = 60;

    private const REFRESH_DAYS = 60;

    public function __construct(private ApiKeys $keys, private TenantContext $context) {}

    /** Where people reach the product; the API answers under /api on the same address. */
    public static function base(): string
    {
        return rtrim((string) config('integrations.app_url'), '/');
    }

    /** A return address an approval may be sent to: https, or this computer's own for a desktop program. */
    public static function acceptableRedirect(string $uri): bool
    {
        $parts = parse_url($uri);

        if (! $parts || isset($parts['fragment']) || isset($parts['user']) || empty($parts['host'])) {
            return false;
        }

        return ($parts['scheme'] ?? '') === 'https'
            || (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost'], true));
    }

    /** @param  list<string>  $redirects */
    public function register(string $name, array $redirects): OauthClient
    {
        return OauthClient::create(['client_id' => 'mc_'.Str::random(40), 'name' => $name, 'redirect_uris' => array_values($redirects)]);
    }

    /** The registered program, only if it asks to be answered at an address it registered. */
    public function client(string $clientId, string $redirectUri): ?OauthClient
    {
        $client = OauthClient::query()->where('client_id', $clientId)->first();

        return $client && in_array($redirectUri, $client->redirect_uris, true) ? $client : null;
    }

    /** @param  list<string>  $scopes */
    public function code(User $user, OauthClient $client, string $redirectUri, string $challenge, array $scopes): string
    {
        $code = Str::random(64);

        Cache::put('mcp-code:'.ApiKeys::hash($code), [
            'user' => $user->id, 'tenant' => $user->tenant_id, 'client' => $client->client_id,
            'redirect' => $redirectUri, 'challenge' => $challenge, 'scopes' => array_values(array_intersect(self::SCOPES, $scopes)),
        ], self::CODE_SECONDS);

        return $code;
    }

    /**
     * The tokens for a code, once, and only to whoever holds the verifier the code was asked with.
     *
     * @return array<string,mixed>|null
     */
    public function exchange(string $code, string $verifier, string $clientId, string $redirectUri): ?array
    {
        $hash = ApiKeys::hash($code);
        $grant = Cache::get('mcp-code:'.$hash);

        // Spent the moment it is presented, right or wrong.
        if ($grant === null || ! Cache::add('mcp-code-used:'.$hash, true, self::CODE_SECONDS)) {
            return null;
        }

        Cache::forget('mcp-code:'.$hash);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        if (! hash_equals($grant['challenge'], $challenge) || $grant['client'] !== $clientId || $grant['redirect'] !== $redirectUri) {
            return null;
        }

        $user = $this->active($grant['user'], $grant['tenant']);
        $client = OauthClient::query()->where('client_id', $clientId)->first();

        if (! $user || ! $client || $grant['scopes'] === []) {
            return null;
        }

        return $this->context->withTenant($user->tenant, function () use ($user, $client, $grant) {
            ['key' => $key, 'plain' => $plain] = $this->keys->issue($user, $client->name, $grant['scopes'], now()->addMinutes(self::ACCESS_MINUTES));
            $key->forceFill(['oauth_client_id' => $client->client_id])->save();

            return $this->tokens($key, $plain);
        });
    }

    /** A new hour for the same connection; the refresh token used is dead from now. */
    public function refresh(string $token, string $clientId): ?array
    {
        $key = $this->context->withoutScope(fn () => ApiKey::query()->where('refresh_hash', ApiKeys::hash($token))->first());

        if (! $key || $key->revoked_at !== null || $key->oauth_client_id !== $clientId || ! $key->refresh_expires_at?->isFuture()
            || ! $this->active($key->created_by, $key->tenant_id)) {
            return null;
        }

        $plain = ApiKeys::MARK.Str::after($key->prefix, ApiKeys::MARK).'_'.Str::random(40);
        $key->forceFill(['key_hash' => ApiKeys::hash($plain), 'expires_at' => now()->addMinutes(self::ACCESS_MINUTES)]);

        return $this->tokens($key, $plain);
    }

    private function tokens(ApiKey $key, string $plain): array
    {
        $refresh = 'mhr_'.Str::random(64);
        $key->forceFill(['refresh_hash' => ApiKeys::hash($refresh), 'refresh_expires_at' => now()->addDays(self::REFRESH_DAYS)])->save();

        return ['access_token' => $plain, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_MINUTES * 60, 'refresh_token' => $refresh, 'scope' => implode(' ', $key->scopes)];
    }

    private function active(?int $userId, int $tenantId): ?User
    {
        $user = User::withoutGlobalScopes()->whereKey($userId)->where('tenant_id', $tenantId)->where('is_active', true)->with('tenant')->first();

        return $user && $user->tenant?->is_active ? $user : null;
    }
}
