<?php

namespace App\Console\Commands;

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
    private const WARN_DAYS = 7;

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
                });
            } catch (Throwable $e) {
                $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                report($e);
            }
        });

        $this->info("Connection watch: {$alerts} ending soon.");

        return self::SUCCESS;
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
            // A refresh token renews itself; only an access token that simply ends needs a person.
            if (blank($connection->credential('refresh_token')) && $ending($connection->setting('expires_at'))) {
                $found[] = ['ads:'.$connection->id, ucfirst(str_replace('_', ' ', $connection->platform))];
            }
        }

        return $found;
    }
}
