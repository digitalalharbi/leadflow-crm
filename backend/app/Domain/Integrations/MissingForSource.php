<?php

namespace App\Domain\Integrations;

use App\Domain\Platform\PlatformAppCatalog;
use App\Domain\Platform\ProviderKeys;
use App\Models\Integration;
use App\Services\Integrations\Providers\LeadProviderInterface;

/**
 * What a source still lacks to work, as NAMES only: one fixed code per missing thing, never a value, never a key's
 * content. The same list the owner's activation sheet (`docs/redesign/M3_OWNER_ACTIVATION_LIST.md`) is written from, so
 * the card and the sheet cannot disagree:
 *
 *   platform_app     the platform's own app is not registered in the console yet
 *   app_review       registered, waiting for the platform's review
 *   workspace_approval  this workspace has not approved the connection
 *   <credential key>  a key this workspace types for itself (for example `access_token`, `app_secret`)
 *
 * Empty list: nothing is missing.
 */
final class MissingForSource
{
    /** @return list<string> */
    public static function names(string $provider, ?Integration $integration, LeadProviderInterface $driver): array
    {
        $missing = [];

        if (ProviderKeys::approvalOnly($provider)) {
            $state = PlatformAppCatalog::liveState($provider);

            if ($state === 'missing') {
                $missing[] = 'platform_app';
            } elseif ($state === 'awaiting_review') {
                $missing[] = 'app_review';
            }

            if ($integration === null || $integration->status !== Integration::CONNECTED) {
                $missing[] = 'workspace_approval';
            }

            return $missing;
        }

        $held = $integration?->configuredCredentialKeys() ?? [];

        foreach ($driver->requiredCredentials() as $key) {
            if (! in_array($key, $held, true) && blank(config("integrations.{$provider}.{$key}"))) {
                $missing[] = (string) $key;
            }
        }

        return $missing;
    }
}
