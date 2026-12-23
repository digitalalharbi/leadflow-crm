<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Models\Tenant;
use App\Services\Integrations\LeadPuller;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Reads a source from its beginning, once, when somebody asks. What it finds old is filed without a word to anybody. */
class ImportSourceHistory implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 900;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(private readonly int $tenantId, private readonly int $integrationId)
    {
        $this->onQueue('heavy');
    }

    public function uniqueId(): string
    {
        return "history-{$this->integrationId}";
    }

    public function handle(LeadPuller $puller, TenantContext $context): void
    {
        $tenant = $context->withoutScope(fn () => Tenant::where('is_active', true)->find($this->tenantId));

        if (! $tenant) {
            return;
        }

        $integration = $context->withTenant($tenant, fn () => Integration::find($this->integrationId));

        if ($integration) {
            $puller->pull($tenant, $integration, history: true);
        }
    }

    /** A history import that stopped halfway: the connection says so, and the company's trail records it. Nothing is retried by itself. */
    public function failed(?Throwable $e): void
    {
        $integration = Integration::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->find($this->integrationId);

        $integration?->forceFill(['last_error' => 'The history import stopped before it finished. Try it again.'])->saveQuietly();

        JobFailures::record($this->tenantId, 'ImportSourceHistory', $e, $integration);
    }
}
