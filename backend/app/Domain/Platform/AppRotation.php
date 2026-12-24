<?php

namespace App\Domain\Platform;

use App\Models\AdConnection;
use App\Models\Integration;
use Illuminate\Support\Facades\DB;

/**
 * What changing a platform app does to the workspaces already connected through it.
 *
 * Only a changed app **id** ends the grants made under the old app: a token belongs to the client that asked for it, so
 * a different client cannot renew it. Replacing the **secret** of the same app leaves every grant valid (the provider
 * keeps honouring tokens it issued), so nobody is sent back to approve again for nothing; if a provider does refuse a
 * renewal later, the token lifecycle flags that workspace on its own and says why.
 *
 * Nothing here reads or writes a token: it only sets the "needs approval again" flag that the workspace's own screen
 * already understands, on rows that came from an approval (`via = oauth`). A hand-entered connection is not touched.
 */
class AppRotation
{
    public const REASON = 'app_changed';

    /** Console key => provider, for every key that is an app's id. */
    public static function idKeys(): array
    {
        $out = [];
        foreach (PlatformAppCatalog::providers() as $provider) {
            if (($key = PlatformAppCatalog::idKey($provider)) !== null) {
                $out[$key] = $provider;
            }
        }

        return $out;
    }

    /** @return array<string, string> console key => provider, for every key of an app (id, secret and extras) */
    public static function keyProviders(): array
    {
        $out = [];
        foreach (PlatformAppCatalog::providers() as $provider) {
            foreach (PlatformAppCatalog::keys($provider) as $key) {
                $out[$key] = $provider;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $changedIdKeys  app ids whose value was replaced by a different one
     * @return array<string, int> provider => workspaces now asked to approve again
     */
    public function reapprove(array $changedIdKeys): array
    {
        $flagged = [];
        $byId = self::idKeys();

        foreach (array_unique($changedIdKeys) as $key) {
            $provider = $byId[$key] ?? null;
            if ($provider === null) {
                continue;
            }

            $flagged[$provider] = match ($provider) {
                'gmail', 'outlook' => $this->flagMailboxes($provider),
                'google_sheets' => 0,
                default => $this->flagAds($provider),
            };
        }

        return $flagged;
    }

    private function flagAds(string $provider): int
    {
        $count = 0;

        // Across every workspace on purpose: the app is the platform's, and so is the consequence of changing it.
        AdConnection::withoutGlobalScopes()->where('platform', $provider)->where('is_active', true)->get()->each(function (AdConnection $c) use (&$count) {
            if (($c->config['via'] ?? null) !== 'oauth' || ($c->config['needs_reconnect'] ?? false) === true) {
                return;
            }
            $c->forceFill(['config' => array_merge((array) $c->config, ['needs_reconnect' => true, 'reconnect_reason' => self::REASON])])->save();
            $count++;
        });

        return $count;
    }

    private function flagMailboxes(string $provider): int
    {
        return DB::table('integrations')
            ->where('provider', $provider)
            ->where('status', Integration::CONNECTED)
            ->update(['status' => Integration::ERROR, 'last_error' => 'reauth_required', 'updated_at' => now()]);
    }
}
