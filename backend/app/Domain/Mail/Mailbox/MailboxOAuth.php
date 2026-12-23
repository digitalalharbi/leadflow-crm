<?php

namespace App\Domain\Mail\Mailbox;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Getting a workspace's own Gmail or Outlook account connected: the authorize address, the one-time code for the
 * tokens, who the account is, and handing it back.
 *
 * The platform's OAuth app (id and secret) belongs to whoever runs «مهتم» and is entered in the console; a workspace
 * only ever approves on the provider's own screen. Both providers get the authorization-code flow with PKCE (S256) on
 * top of the signed state, so a code stolen from a redirect is useless without the verifier that never left the server.
 *
 * Scopes are the narrowest that do the job:
 *   Gmail     gmail.send (send) and gmail.readonly (read replies). Both are "restricted" by Google, which reviews the
 *             app before more than a hundred accounts can use it; that review is the platform owner's, not code.
 *   Outlook   Mail.Send, Mail.Read, offline_access and User.Read (to learn the address). Nothing that can delete or
 *             move mail, and no other people's mailboxes.
 */
class MailboxOAuth
{
    private const GOOGLE_AUTHORIZE = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const GOOGLE_TOKEN = 'https://oauth2.googleapis.com/token';

    private const GOOGLE_REVOKE = 'https://oauth2.googleapis.com/revoke';

    public const GOOGLE_SCOPES = [
        'https://www.googleapis.com/auth/gmail.send',
        'https://www.googleapis.com/auth/gmail.readonly',
    ];

    public const MICROSOFT_SCOPES = ['offline_access', 'Mail.Send', 'Mail.Read', 'User.Read'];

    /** Whether the platform can offer this provider at all. Ours to fix, never a workspace's. */
    public function configured(string $provider): bool
    {
        return Mailbox::supports($provider)
            && filled(config(Mailbox::appConfig($provider).'.client_id'))
            && filled(config(Mailbox::appConfig($provider).'.client_secret'));
    }

    /** On /api, which reaches the API behind every proxy this ships with: a new provider needs no server change. */
    public function redirectUri(string $provider): string
    {
        return rtrim((string) config('integrations.app_url'), '/')."/api/v1/oauth/mailbox/{$provider}/callback";
    }

    /** A fresh PKCE pair: the verifier stays on the server, only its hash goes to the provider. */
    public static function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    public function authorizeUrl(string $provider, string $state, string $challenge, ?string $loginHint = null): string
    {
        if (! $this->configured($provider)) {
            throw new RuntimeException('Mailbox provider is not configured on this platform.');
        }

        $common = [
            'client_id' => config(Mailbox::appConfig($provider).'.client_id'),
            'redirect_uri' => $this->redirectUri($provider),
            'response_type' => 'code',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ];

        if ($provider === Mailbox::OUTLOOK) {
            return $this->microsoftBase().'/authorize?'.http_build_query($common + [
                'scope' => implode(' ', self::MICROSOFT_SCOPES),
                'response_mode' => 'query',
                // A fresh consent screen, so the person picks the account to connect, not whichever one is signed in.
                'prompt' => 'select_account',
            ]);
        }

        // Offline with a fresh consent: without both, Google issues no refresh token and the mailbox dies within the hour.
        return self::GOOGLE_AUTHORIZE.'?'.http_build_query($common + array_filter([
            'scope' => implode(' ', self::GOOGLE_SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'login_hint' => $loginHint,
        ]));
    }

    /**
     * @return array{access_token:string, refresh_token:string, expires_at:string, scope:string}
     *
     * @throws RuntimeException with a reason code only: a provider's reply carries tokens and is never repeated
     */
    public function exchange(string $provider, string $code, string $verifier): array
    {
        $form = [
            'client_id' => config(Mailbox::appConfig($provider).'.client_id'),
            'client_secret' => config(Mailbox::appConfig($provider).'.client_secret'),
            'code' => $code,
            'code_verifier' => $verifier,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri($provider),
        ];

        if ($provider === Mailbox::OUTLOOK) {
            $form['scope'] = implode(' ', self::MICROSOFT_SCOPES);
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout(15)->post($this->tokenUrl($provider), $form);
        } catch (\Throwable $e) {
            Log::warning('mailbox.exchange_transport_failed', ['provider' => $provider, 'exception' => $e::class]);

            throw new RuntimeException('unreachable');
        }

        if ($response->failed()) {
            Log::warning('mailbox.exchange_refused', ['provider' => $provider, 'status' => $response->status(), 'error' => $response->json('error')]);

            throw new RuntimeException('exchange_failed');
        }

        $body = (array) $response->json();

        if (blank($body['access_token'] ?? null)) {
            throw new RuntimeException('no_access_token');
        }

        // A grant that cannot be renewed looks perfect for an hour and then stops: refused now, with a reason.
        if (blank($body['refresh_token'] ?? null)) {
            throw new RuntimeException('no_refresh_token');
        }

        $scope = (string) ($body['scope'] ?? '');

        if ($scope !== '' && ! $this->scopesGranted($provider, $scope)) {
            // The person unticked "read" or "send" on the consent screen: a half-working mailbox is worse than none.
            throw new RuntimeException('insufficient_scope');
        }

        return [
            'access_token' => $body['access_token'],
            'refresh_token' => $body['refresh_token'],
            'expires_at' => now()->addSeconds((int) ($body['expires_in'] ?? 3600))->toIso8601String(),
            'scope' => $scope,
        ];
    }

    /** Whether everything the product needs was actually granted (providers return the granted set). */
    private function scopesGranted(string $provider, string $granted): bool
    {
        $have = array_map('strtolower', preg_split('/\s+/', trim($granted)) ?: []);
        $need = $provider === Mailbox::OUTLOOK ? ['mail.send', 'mail.read'] : array_map('strtolower', self::GOOGLE_SCOPES);

        foreach ($need as $scope) {
            // Microsoft answers with full resource URIs for some tenants (`.../Mail.Send`).
            if (! collect($have)->contains(fn (string $g) => $g === $scope || str_ends_with($g, '/'.$scope))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Who the account is, from the provider itself. The address a message will leave from is whatever the provider says
     * it is, never what a person typed.
     *
     * @return array{address:string, name:?string}
     *
     * @throws RuntimeException
     */
    public function profile(string $provider, string $accessToken): array
    {
        try {
            if ($provider === Mailbox::OUTLOOK) {
                $reply = Http::withToken($accessToken)->acceptJson()->timeout(15)->get('https://graph.microsoft.com/v1.0/me', ['$select' => 'mail,userPrincipalName,displayName']);
                $address = $reply->json('mail') ?: $reply->json('userPrincipalName');
                $name = $reply->json('displayName');
            } else {
                $reply = Http::withToken($accessToken)->acceptJson()->timeout(15)->get('https://gmail.googleapis.com/gmail/v1/users/me/profile');
                $address = $reply->json('emailAddress');
                $name = null;
            }
        } catch (\Throwable $e) {
            Log::warning('mailbox.profile_transport_failed', ['provider' => $provider, 'exception' => $e::class]);

            throw new RuntimeException('unreachable');
        }

        if ($reply->failed() || ! is_string($address) || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('no_address');
        }

        return ['address' => strtolower($address), 'name' => is_string($name) && $name !== '' ? $name : null];
    }

    /**
     * Stores the grant against the connection for this account.
     *
     * A connection is one provider account: connecting the same address again updates its row (and carries on where
     * its reading stopped); a different address is a row of its own. `$ownerId` makes it a person's own mailbox
     * rather than the workspace's shared one.
     *
     * `inbound_cursor` starts at the moment of connecting: a mailbox's history is somebody's private mail, and only
     * what arrives from now on is read.
     */
    public function store(string $provider, array $tokens, array $profile, ?int $ownerId = null): Integration
    {
        $enum = Mailbox::enum($provider)->value;
        $rows = Integration::where('provider', $enum)->get();
        $connection = $rows->first(fn (Integration $i) => strtolower((string) ($i->config['address'] ?? '')) === $profile['address'] && Mailbox::ownerId($i) === $ownerId)
            // A disconnected shared row left by an earlier connection is reused rather than piling up.
            ?? ($ownerId === null ? $rows->first(fn (Integration $i) => ! Mailbox::isPersonal($i) && $i->status === Integration::NOT_CONNECTED && blank($i->config['address'] ?? null)) : null)
            ?? new Integration(['provider' => $enum]);
        $sameAccount = strtolower((string) ($connection->config['address'] ?? '')) === $profile['address'];

        $connection->fill([
            // Unique per workspace and provider by its address: two accounts of one provider can live side by side.
            'name' => Mailbox::label($provider).' · '.$profile['address'],
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'last_error' => null,
            'consecutive_failures' => 0,
            'next_attempt_at' => null,
        ]);
        $connection->credentials = $tokens;
        $connection->config = array_merge($connection->config ?? [], [
            'address' => $profile['address'],
            'name' => $profile['name'],
            'owner_user_id' => $ownerId,
            // Reconnecting the same account carries on where it stopped; a different account starts from now.
            'inbound_cursor' => $sameAccount ? ($connection->config['inbound_cursor'] ?? now()->toIso8601String()) : now()->toIso8601String(),
        ]);
        $connection->save();

        return $connection;
    }

    /**
     * Hands the grant back where the provider allows it, then drops our copy.
     *
     * Google has a revoke endpoint. Microsoft has none for an app's own token: the grant ends when the person removes
     * the app at account.microsoft.com, so for Outlook we drop our copy and say so. Best effort either way: a workspace
     * that pressed disconnect must not still be connected.
     */
    public function revoke(Integration $connection): void
    {
        $provider = Mailbox::providerOf($connection);
        $token = $connection->credentials['refresh_token'] ?? null;

        if ($provider === Mailbox::GMAIL && filled($token)) {
            try {
                Http::asForm()->timeout(10)->post(self::GOOGLE_REVOKE, ['token' => $token]);
            } catch (\Throwable $e) {
                Log::info('mailbox.revoke_failed', ['exception' => $e::class]);
            }
        }

        $connection->forceFill([
            'credentials' => [],
            'config' => array_diff_key($connection->config ?? [], array_flip(['inbound_cursor'])),
            'status' => Integration::NOT_CONNECTED,
            'last_error' => null,
            'consecutive_failures' => 0,
            'next_attempt_at' => null,
        ])->save();
    }

    public function tokenUrl(string $provider): string
    {
        return $provider === Mailbox::OUTLOOK ? $this->microsoftBase().'/token' : self::GOOGLE_TOKEN;
    }

    private function microsoftBase(): string
    {
        $tenant = (string) config('integrations.mailbox_microsoft.tenant', 'common');

        return 'https://login.microsoftonline.com/'.rawurlencode($tenant !== '' ? $tenant : 'common').'/oauth2/v2.0';
    }
}
