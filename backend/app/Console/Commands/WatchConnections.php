<?php

namespace App\Console\Commands;

use App\Domain\Integrations\ConnectionTruth;
use App\Domain\Integrations\SyncHealthBoard;
use App\Domain\Notifications\ImportantAlerts;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/** Tells the admins a week before a connection's access ends, instead of after the leads have stopped. */
class WatchConnections extends Command
{
    private const WARN_DAYS = ConnectionTruth::WARN_DAYS;

    protected $signature = 'leadflow:watch-connections';

    protected $description = 'Alert the admins when a connection is about to expire';

    public function handle(TenantContext $context): int
    {
        $alerts = 0;

        $context->withoutScope(fn () => Tenant::where('is_active', true)->get())->each(function (Tenant $tenant) use ($context, &$alerts) {
            try {
                $context->withTenant($tenant, function () use ($tenant, &$alerts) {
                    foreach ($this->endingSoon() as [$thing, $name]) {
                        ImportantAlerts::integrationFailure($tenant->id, 'connection_expiring', $thing, ['provider_name' => $name]);
                        $alerts++;
                    }

                    $alerts += $this->syncProblems($tenant->id);
                });
            } catch (Throwable $e) {
                $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                report($e);
            }
        });

        $this->info("Connection watch: {$alerts} ending soon.");

        return self::SUCCESS;
    }

    /**
     * A source whose reads fail or run late (the sync-health board's own rule and threshold) is told once, louder if it
     * lasts, and closed when it reads again. A source that stopped sending (`silent`: the board's own threshold, the
     * owner's per-source `silent_after_hours` first) is told apart as `source_silent` and closed when leads arrive again.
     */
    private function syncProblems(int $tenantId): int
    {
        $told = 0;

        foreach (app(SyncHealthBoard::class)->build()['sources'] as $source) {
            $status = $source['delivery']['status'] ?? null;
            $thing = 'sync:'.$source['id'];

            if ($source['active'] && in_array($status, ['failing', 'late'], true)) {
                ImportantAlerts::integrationFailure($tenantId, 'source_sync_failing', $thing, ['provider_name' => $source['name'] ?: $source['provider']]);
                $told++;
            } elseif ($status === 'ok' || ! $source['active']) {
                ImportantAlerts::integrationRecovered($tenantId, 'source_sync_failing', $thing);
            }

            if ($source['active'] && $status === 'silent') {
                ImportantAlerts::integrationFailure($tenantId, 'source_silent', $thing, ['provider_name' => $source['name'] ?: $source['provider']]);
                $told++;
            } else {
                ImportantAlerts::integrationRecovered($tenantId, 'source_silent', $thing);
            }
        }

        return $told;
    }

    /** @return list<array{string,string}> */
    private function endingSoon(): array
    {
        $soon = now()->addDays(self::WARN_DAYS);
        $ending = fn (mixed $at): bool => is_string($at) && $at !== '' && Carbon::parse($at)->lte($soon);
        $found = [];

        foreach (Integration::query()->where('is_active', true)->get() as $integration) {
            if ($ending(data_get($integration->credentials, 'expires_at'))) {
                $found[] = ['integration:'.$integration->id, $integration->name ?: $integration->provider->value];
            }
        }

        foreach (AdConnection::query()->where('is_active', true)->get() as $connection) {
            // `expires_at` is the end of the grant itself: an access token with nothing to renew it, or a refresh token
            // that is not extended by use (LinkedIn's, 365 days). A short-lived access token that a refresh token renews
            // is kept in `access_expires_at`, which is never a deadline, so it is not read here.
            if ($ending($connection->setting('expires_at'))) {
                $found[] = ['ads:'.$connection->id, ucfirst(str_replace('_', ' ', $connection->platform))];
            }
        }

        return $found;
    }
}
