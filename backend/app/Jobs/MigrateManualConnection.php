<?php

namespace App\Jobs;

use App\Domain\Platform\ManualConnectionMigration;
use App\Models\AdConnection;
use App\Models\Tenant;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** After a hand-typed ad connection is approved: prove the approval loses nothing, then promote it and read the account. */
class MigrateManualConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $tries = 1;

    public function __construct(private readonly int $tenantId, private readonly string $platform)
    {
        $this->onQueue('heavy');
    }

    public function uniqueId(): string
    {
        return "ads-migrate-{$this->tenantId}-{$this->platform}";
    }

    public function handle(ManualConnectionMigration $migration, TenantContext $context): void
    {
        $tenant = $context->withoutScope(fn () => Tenant::where('is_active', true)->find($this->tenantId));

        if (! $tenant) {
            return;
        }

        $result = $context->withTenant($tenant, fn () => $migration->run($this->platform));

        if ($result === 'done') {
            SyncAdConnection::dispatch($this->tenantId, $this->platform);
        }
    }

    /** The check never finished: the old connection is untouched, the approval's tokens are dropped, and the trail says so. */
    public function failed(?Throwable $e): void
    {
        $connection = AdConnection::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('platform', $this->platform)->first();

        $connection?->forceFill(['pending_credentials' => null, 'migration_state' => 'failed', 'migration_note' => 'check_failed', 'migration_at' => now()])->saveQuietly();

        JobFailures::record($this->tenantId, 'MigrateManualConnection', $e, $connection, ['platform' => $this->platform]);
    }
}
