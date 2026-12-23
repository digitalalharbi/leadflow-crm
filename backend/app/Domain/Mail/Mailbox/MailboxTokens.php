<?php

namespace App\Domain\Mail\Mailbox;

use App\Domain\Notifications\ImportantAlerts;
use App\Models\Integration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Keeping a mailbox connection usable.
 *
 * An access token lasts about an hour, so renewing is the ordinary case. It is done ahead of expiry, under a lock per
 * connection: Microsoft rotates the refresh token on every renewal, and two workers renewing at once would each spend
 * the same one — the loser then holds a dead token and the workspace is told to reconnect for nothing.
 *
 * Only a grant the provider has withdrawn marks the connection `needs reconnect` (status error, reason on it). A
 * provider that merely could not be reached leaves it connected: the next send or sync tries again.
 */
class MailboxTokens
{
    private const SKEW_SECONDS = 120;

    public function __construct(private MailboxOAuth $oauth) {}

    /** A token that works now, or null when the connection cannot be made usable (the reason is on the connection). */
    public function accessToken(Integration $connection): ?string
    {
        if ($this->fresh($connection)) {
            return $connection->credentials['access_token'];
        }

        return Cache::lock('mailbox-refresh:'.$connection->id, 20)->block(10, function () use ($connection) {
            // Another worker may have renewed while this one waited for the lock.
            $connection->refresh();

            return $this->fresh($connection) ? $connection->credentials['access_token'] : $this->refresh($connection);
        });
    }

    /**
     * Runs a request with a good token. On a 401 it renews once and tries again, and only a second 401 means the grant
     * was revoked. Null when no token could be had at all (the reason is on the connection).
     *
     * @param  callable(string):Response  $do
     */
    public function call(Integration $connection, callable $do): ?Response
    {
        $token = $this->accessToken($connection);

        if ($token === null) {
            return null;
        }

        $response = $do($token);

        if ($response->status() === 401) {
            $token = $this->refresh($connection);

            if ($token === null) {
                return null;
            }

            $response = $do($token);

            if ($response->status() === 401) {
                $this->rejected($connection);
            }
        }

        return $response;
    }

    private function fresh(Integration $connection): bool
    {
        $credentials = $connection->credentials ?? [];
        $expiresAt = $credentials['expires_at'] ?? null;

        return filled($credentials['access_token'] ?? null)
            && $expiresAt !== null
            && strtotime((string) $expiresAt) - self::SKEW_SECONDS > time();
    }

    public function refresh(Integration $connection): ?string
    {
        $provider = Mailbox::providerOf($connection);
        $credentials = $connection->credentials ?? [];
        $refreshToken = $credentials['refresh_token'] ?? null;

        if (! $this->oauth->configured($provider)) {
            // The platform's app was removed: nobody can renew, and it is not the workspace's to fix.
            $this->fail($connection, 'oauth_not_configured', false);

            return null;
        }

        if (blank($refreshToken)) {
            $this->fail($connection, 'no_refresh_token', true);

            return null;
        }

        $form = [
            'client_id' => config(Mailbox::appConfig($provider).'.client_id'),
            'client_secret' => config(Mailbox::appConfig($provider).'.client_secret'),
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ];

        if ($provider === Mailbox::OUTLOOK) {
            $form['scope'] = implode(' ', MailboxOAuth::MICROSOFT_SCOPES);
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout(15)->post($this->oauth->tokenUrl($provider), $form);
        } catch (\Throwable $e) {
            Log::warning('mailbox.refresh_transport_failed', ['integration' => $connection->uuid, 'exception' => $e::class]);

            return null;
        }

        if ($response->failed()) {
            // `invalid_grant` is the one that means a person must act; anything else is worth another try.
            $permanent = $response->json('error') === 'invalid_grant';
            Log::info('mailbox.refresh_refused', ['integration' => $connection->uuid, 'status' => $response->status(), 'error' => $response->json('error')]);

            if ($permanent) {
                $this->fail($connection, 'reauth_required', true);
            }

            return null;
        }

        $token = $response->json('access_token');

        if (blank($token)) {
            return null;
        }

        $connection->forceFill([
            'credentials' => array_merge($credentials, array_filter([
                'access_token' => $token,
                // Microsoft rotates it; Google keeps the one we have.
                'refresh_token' => $response->json('refresh_token') ?: $refreshToken,
                'expires_at' => now()->addSeconds((int) ($response->json('expires_in') ?? 3600))->toIso8601String(),
            ])),
            'status' => Integration::CONNECTED,
            'last_error' => null,
        ])->save();

        return $token;
    }

    private function fail(Integration $connection, string $reason, bool $alert): void
    {
        $connection->forceFill(['status' => Integration::ERROR, 'last_error' => $reason])->save();

        if ($alert) {
            ImportantAlerts::integrationFailure((int) $connection->tenant_id, 'provider_disconnected', 'mailbox:'.$connection->id, ['provider_name' => Mailbox::label(Mailbox::providerOf($connection))]);
        }
    }

    /** A provider said 401 to a token we thought was good: it was revoked early. Mark it so the person is told. */
    public function rejected(Integration $connection): void
    {
        $this->fail($connection, 'reauth_required', true);
    }
}
