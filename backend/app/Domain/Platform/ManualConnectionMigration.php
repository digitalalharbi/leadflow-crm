<?php

namespace App\Domain\Platform;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Campaigns\AdPlatformRegistry;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Services\AuditLogger;
use Throwable;

/**
 * Moves a hand-typed ad connection to an approval without ever cutting it.
 *
 * The approval's tokens wait on the connection. A read with them must list every ad account the workspace already
 * holds or has chosen, with none repeated; only then do they replace the old keys, the old secret is gone, and the
 * trail names which keys were cleared (names only). Any other outcome leaves the old connection exactly as it was and
 * says why, so the workspace can approve again.
 */
final class ManualConnectionMigration
{
    public function __construct(private AdPlatformRegistry $registry, private AdOAuth $oauth, private AuditLogger $audit) {}

    /** Runs inside the workspace's tenant context. @return 'done'|'failed'|'skipped' */
    public function run(string $platform): string
    {
        $connection = AdConnection::query()->where('platform', $platform)->first();

        if ($connection === null || $connection->migration_state !== 'verifying' || empty($connection->pending_credentials)) {
            return 'skipped';
        }

        $reason = $this->verify($connection, $platform);

        if ($reason !== null) {
            $connection->forceFill(['pending_credentials' => null, 'migration_state' => 'failed', 'migration_note' => $reason, 'migration_at' => now()])->save();
            $this->audit->log('ad_connection.migration_failed', null, $connection, ['platform' => $platform, 'reason' => $reason]);

            return 'failed';
        }

        $cleared = array_keys(array_filter((array) $connection->credentials, 'filled'));
        $this->oauth->store($platform, (array) $connection->pending_credentials, true);
        $this->audit->log('ad_connection.migrated', null, $connection->refresh(), ['platform' => $platform, 'cleared_keys' => $cleared]);

        return 'done';
    }

    /** @return string|null why it must not be promoted, or null when nothing would be lost */
    private function verify(AdConnection $connection, string $platform): ?string
    {
        $probe = $connection->replicate();
        $probe->credentials = array_diff_key((array) $connection->pending_credentials, ['expires_at' => 1, 'access_expires_at' => 1, 'granted_scopes' => 1]);
        $probe->config = ['via' => 'oauth'] + array_diff_key((array) $connection->config, ['via' => 1]);

        try {
            $rows = $this->registry->get($platform)->accounts($probe);
        } catch (Throwable) {
            return 'read_failed';
        }

        $new = array_map(fn (array $row) => (string) $row['external_id'], $rows);

        if (count($new) !== count(array_unique($new))) {
            return 'duplicate_accounts';
        }

        $held = AdAccount::query()->where('platform', $platform)->pluck('external_id')->map(fn ($id) => (string) $id)
            ->merge(array_map('strval', (array) $connection->setting('account_ids', [])))->unique();

        return $held->diff($new)->isNotEmpty() ? 'accounts_lost' : null;
    }
}
