<?php

namespace App\Jobs;

use App\Models\IntegrationCatchup;
use App\Models\Tenant;
use App\Services\Integrations\SourceCatchUp;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** One retrospective catch-up read of a source, on the heavy queue. Starting it again resumes from its checkpoint. */
class RunSourceCatchup implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 900;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(private readonly int $tenantId, private readonly int $catchupId)
    {
        $this->onQueue('heavy');
    }

    public function uniqueId(): string
    {
        return "catchup-{$this->catchupId}";
    }

    public function handle(SourceCatchUp $catchUp, TenantContext $context): void
    {
        $tenant = $context->withoutScope(fn () => Tenant::where('is_active', true)->find($this->tenantId));
        $row = $tenant ? $context->withTenant($tenant, fn () => IntegrationCatchup::query()->find($this->catchupId)) : null;

        if ($row && in_array($row->status, [IntegrationCatchup::QUEUED, IntegrationCatchup::RUNNING], true)) {
            $catchUp->run($row);
        }
    }

    /** A worker that died mid-read: the row says so, keeps its checkpoint, and waits for a person to resume it. */
    public function failed(?Throwable $e): void
    {
        $row = IntegrationCatchup::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->find($this->catchupId);

        $row?->forceFill(['status' => IntegrationCatchup::FAILED, 'last_error' => 'worker_stopped', 'finished_at' => now()])->saveQuietly();

        JobFailures::record($this->tenantId, 'RunSourceCatchup', $e, $row?->integration);
    }
}
