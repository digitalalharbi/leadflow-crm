<?php

namespace App\Domain\Mail\Mailbox;

use App\Enums\IntegrationProvider;
use App\Models\Integration;

/**
 * The two mailbox providers a workspace can connect, and what is different about each.
 *
 * Everything else — the grant, the tokens, the door out, the way back in — is written once against this and
 * branches only where Google and Microsoft genuinely differ.
 */
final class Mailbox
{
    public const GMAIL = 'gmail';

    public const OUTLOOK = 'outlook';

    public const PROVIDERS = [self::GMAIL, self::OUTLOOK];

    /** Where a person who cannot be reached by refresh is told to go: the mail provider's own list of connected apps. */
    public static function supports(string $provider): bool
    {
        return in_array($provider, self::PROVIDERS, true);
    }

    public static function enum(string $provider): IntegrationProvider
    {
        return $provider === self::OUTLOOK ? IntegrationProvider::Outlook : IntegrationProvider::Gmail;
    }

    /** The platform's OAuth app for this provider, as config paths. */
    public static function appConfig(string $provider): string
    {
        return $provider === self::OUTLOOK ? 'integrations.mailbox_microsoft' : 'integrations.mailbox_google';
    }

    public static function providerOf(Integration $integration): string
    {
        $value = $integration->provider instanceof \BackedEnum ? $integration->provider->value : (string) $integration->provider;

        return $value === self::OUTLOOK ? self::OUTLOOK : self::GMAIL;
    }

    /** What the person sees it called. */
    public static function label(string $provider): string
    {
        return $provider === self::OUTLOOK ? 'Outlook' : 'Gmail';
    }

    /** Reasons on a connection that only connecting again can fix. */
    public const RECONNECT_REASONS = ['reauth_required', 'no_refresh_token', 'insufficient_scope'];

    public static function needsReconnect(?Integration $integration): bool
    {
        return $integration !== null
            && $integration->status === Integration::ERROR
            && in_array($integration->last_error, self::RECONNECT_REASONS, true);
    }

    /** The person a personal mailbox belongs to; null for the workspace's shared one. */
    public static function ownerId(Integration $integration): ?int
    {
        $owner = $integration->config['owner_user_id'] ?? null;

        return $owner === null || $owner === '' ? null : (int) $owner;
    }

    public static function isPersonal(Integration $integration): bool
    {
        return self::ownerId($integration) !== null;
    }

    /** A connection that can send and be read right now. */
    public static function usable(Integration $integration): bool
    {
        return $integration->is_active
            && $integration->status === Integration::CONNECTED
            && filled($integration->credentials['refresh_token'] ?? null)
            && filled($integration->config['address'] ?? null);
    }

    /**
     * The shared mailbox of a provider: the workspace's own, never one that belongs to a person.
     * A connected one wins over a leftover disconnected row.
     */
    public static function sharedRow(string $provider): ?Integration
    {
        return Integration::where('provider', self::enum($provider)->value)->get()
            ->filter(fn (Integration $i) => ! self::isPersonal($i))
            ->sortByDesc(fn (Integration $i) => $i->status === Integration::CONNECTED ? 1 : 0)
            ->first();
    }
}
