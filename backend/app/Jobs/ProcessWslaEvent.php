<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Services\Whatsapp\Wsla\NormalizedWslaEvent;
use App\Services\Whatsapp\Wsla\WslaPipeline;
use App\Support\JobFailures;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one normalized WSLA event through the pipeline. Carries the integration id and the normalized fields only: the raw
 * delivery never travels through the queue. Safe to run twice — the pipeline's claim makes the second run a no-op.
 */
class ProcessWslaEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param  array<string,mixed>  $event */
    public function __construct(public int $integrationId, public array $event) {}

    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(WslaPipeline $pipeline): void
    {
        $integration = Integration::withoutGlobalScopes()->find($this->integrationId);

        if ($integration === null || ! $integration->is_active) {
            return;
        }

        $pipeline->handle($integration, NormalizedWslaEvent::fromArray($this->event));
    }

    /** What is lost is one customer event; the trail says which integration, never the event itself. */
    public function failed(?Throwable $e): void
    {
        $integration = Integration::withoutGlobalScopes()->find($this->integrationId);

        JobFailures::record($integration?->tenant_id, 'ProcessWslaEvent', $e, $integration);
    }
}
