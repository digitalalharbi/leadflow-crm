<?php

namespace App\Jobs;

use App\Domain\Campaigns\CampaignSyncer;
use App\Models\AdConnection;
use App\Models\Tenant;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** The first read of a newly approved ad account, so its campaigns are there without anybody pressing anything. */
class SyncAdConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public int $tries = 2;

    public array $backoff = [120];

    public function __construct(private readonly int $tenantId, private readonly string $platform)
    {
        $this->onQueue('heavy');
    }

    public function uniqueId(): string
    {
        return "ads-{$this->tenantId}-{$this->platform}";
    }

    public function handle(CampaignSyncer $syncer, TenantContext $context): void
    {
        $tenant = $context->withoutScope(fn () => Tenant::where('is_active', true)->find($this->tenantId));

        if (! $tenant) {
            return;
        }

        $context->withTenant($tenant, function () use ($syncer) {
            $connection = AdConnection::for($this->platform);

            if ($connection !== null) {
                $syncer->sync($connection, 30);
            }
        });
    }

    /** The first read of an approved ad account never finished: the connection says so, and the trail records it. */
    public function failed(?Throwable $e): void
    {
        $connection = AdConnection::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->where('platform', $this->platform)->first();

        $connection?->forceFill(['last_error' => 'The first read of this ad account did not finish. Try syncing again.'])->saveQuietly();

        JobFailures::record($this->tenantId, 'SyncAdConnection', $e, $connection, ['platform' => $this->platform]);
    }
}
