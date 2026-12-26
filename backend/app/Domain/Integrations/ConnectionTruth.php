<?php

namespace App\Domain\Integrations;

use App\Domain\Campaigns\AdOAuth;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What one channel really is right now, in the few words a person can act on, and the one thing to do next.
 *
 * It reads, from evidence, and stores nothing. A channel can be connected two ways: a source row the company filled
 * (`Integration`) or an ad account approved on the platform (`AdConnection`); the board used to look only at the first,
 * so an approved account read as "not connected". Both are read here, under the tenant scope, so a company sees only its
 * own connection and never another's.
 *
 *   awaiting_credentials  the platform's own app is not entered in the console, so one-press approval cannot start
 *   idle                  nothing connected
 *   connected             connected and nothing wrong
 *   expiring              the grant ends within a week and only approving again helps
 *   backing_off           the source failed and is paused until the time shown
 *   failing               the last call or some rows failed
 *   reconnect             the platform refused the grant: only approving again helps
 *   paused                connected, switched off by a person
 *
 * The next action is one of: connect, reconnect, resume, retry, test, none. A token that renews itself is never reported
 * as expiring; the grant's own end (a refresh token, or a token with no refresh) is.
 */
class ConnectionTruth
{
    /** Days ahead of a grant's end that the board turns it amber, the same window the daily alert uses. */
    public const WARN_DAYS = 7;

    /** Channels whose card can be approved on the platform. */
    private const OAUTH = ['meta', 'tiktok', 'google_ads', 'snapchat', 'linkedin', 'x'];

    /** @var array<int|string,Collection<string,AdConnection>> read once per workspace, never shared between two */
    private array $ads = [];

    /**
     * @param  array<string,mixed>  $row  the channel's health row
     * @return array<string,mixed>
     */
    public function read(string $key, array $row, ?Integration $integration, int $failed, bool $pullable): array
    {
        $ad = $this->ads()->get($key);
        $adLive = $ad !== null && $ad->is_active && filled($ad->credentials);

        $configured = (bool) ($row['configured'] ?? false) || $adLive || (bool) ($row['connected'] ?? false);
        $paused = $integration !== null && ! $integration->is_active && $configured && ! $adLive;
        $reconnect = (bool) ($row['needs_reconnect'] ?? false) || ($ad !== null && $this->adNeedsReconnect($ad));
        // A channel whose real sends are refused is failing however good its saved credentials look.
        $sendDown = ($row['send']['state'] ?? null) === 'down';
        $error = $sendDown || filled($row['last_error'] ?? null) || ($adLive && filled($ad->last_error) && ! $this->isRenewalNoise((string) $ad->last_error));
        $backingOff = $pullable && $integration?->isBackingOff() === true;
        $expiresAt = $this->grantEnd($integration, $ad);
        $expiring = $expiresAt !== null && $expiresAt->lte(now()->addDays(self::WARN_DAYS));
        $oauth = in_array($key, self::OAUTH, true) ? app(AdOAuth::class)->available($key) : null;

        $status = match (true) {
            $reconnect => 'reconnect',
            $backingOff => 'backing_off',
            // Messages that failed before the channel proved itself again are counted on the card, not held against the connection.
            $error || ($failed > 0 && ($row['send']['proven'] ?? false) !== true) => 'failing',
            $expiring => 'expiring',
            $paused => 'paused',
            $configured => 'connected',
            $oauth === false && ($row['blocker'] ?? null) !== 'awaiting_first_event' => 'awaiting_credentials',
            ($row['blocker'] ?? null) === 'platform_not_configured' => 'awaiting_credentials',
            default => 'idle',
        };

        $testVia = match (true) {
            $adLive => 'ads',
            $integration !== null && $configured && $pullable => 'integration',
            default => null,
        };

        $action = match ($status) {
            'reconnect', 'expiring' => 'reconnect',
            'idle', 'awaiting_credentials' => 'connect',
            'paused' => 'resume',
            'backing_off', 'failing' => ($pullable || $key === 'google_sheets') ? 'retry' : ($testVia !== null ? 'test' : 'none'),
            default => $testVia !== null ? 'test' : 'none',
        };

        return [
            'status' => $status,
            'action' => $action,
            'expires_at' => $expiresAt?->toIso8601String(),
            'backing_off_until' => $backingOff ? $integration->next_attempt_at?->toIso8601String() : null,
            'consecutive_failures' => $integration !== null ? (int) $integration->consecutive_failures : null,
            // Null for a channel that is not approved on a platform at all; false while the console holds no app keys.
            'oauth_available' => $oauth,
            'test_via' => $testVia,
            'paused' => $paused,
            // Why the board says failing when no error was saved: what the last real sends said. Null when nothing is wrong.
            'send_down' => $sendDown ? ['group' => $row['send']['group'], 'actor' => $row['send']['actor'], 'failures' => $row['send']['failures'], 'since' => $row['send']['last_failure_at']] : null,
        ];
    }

    /**
     * When the grant ends, if the platform said so: the access token of a source with no way to renew, or the refresh
     * token's own end. An access token that is renewed by a refresh token is not a deadline.
     */
    private function grantEnd(?Integration $integration, ?AdConnection $ad): ?Carbon
    {
        $dates = [];

        if ($ad !== null && $ad->is_active) {
            $dates[] = $ad->setting('expires_at');
        }

        if ($integration !== null && $integration->is_active) {
            $dates[] = data_get($integration->credentials, 'expires_at');
        }

        $dates = array_filter($dates, fn ($d) => is_string($d) && $d !== '');

        return $dates === [] ? null : Carbon::parse(min($dates));
    }

    private function adNeedsReconnect(AdConnection $ad): bool
    {
        if (! $ad->is_active || $ad->setting('via') !== 'oauth') {
            return false;
        }

        $end = $ad->setting('expires_at');

        return $ad->setting('needs_reconnect') === true || (is_string($end) && $end !== '' && Carbon::parse($end)->isPast());
    }

    /** A renewal that was only delayed is not a failure the person can fix. */
    private function isRenewalNoise(string $error): bool
    {
        return $error === 'refresh_unavailable' || str_starts_with($error, 'reconnect_needed:');
    }

    /** @return Collection<string,AdConnection> */
    private function ads(): Collection
    {
        $tenant = app(TenantContext::class)->get()?->id ?? 'none';

        return $this->ads[$tenant] ??= AdConnection::query()->get()->keyBy('platform');
    }
}
