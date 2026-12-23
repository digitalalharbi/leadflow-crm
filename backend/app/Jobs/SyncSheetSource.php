<?php

namespace App\Jobs;

use App\Domain\Sheets\SheetImporter;
use App\Models\SheetSource;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One pass over one sheet.
 *
 * A job per source rather than one that walks them all: a workspace whose grant
 * was revoked must not stop every other workspace's sheet from syncing, and a
 * first import of several thousand rows must not hold the queue behind it.
 */
class SyncSheetSource implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * One sync per sheet in flight. The sweep runs every minute and a ping can
     * arrive at any time; two syncs of one sheet would read the same rows
     * twice and race on its cursor.
     */
    public int $uniqueFor = 1000;

    public function uniqueId(): string
    {
        return 'sheet-'.$this->sourceId;
    }

    public int $tries = 2;

    public array $backoff = [60];

    public function __construct(
        private readonly int $sourceId,
        private readonly string $trigger = 'scheduled',
    ) {
        // A big sheet must not hold up the worker everyday requests rely on.
        $this->onQueue('heavy');
    }

    public function handle(SheetImporter $importer, TenantContext $context): void
    {
        /*
         * Without the tenant scope, which fails closed outside a request. Scoped,
         * a queued sync would find no source at all and every sheet in the
         * product would quietly stop importing with nothing in the log.
         */
        $source = SheetSource::withoutGlobalScopes()->with('tenant')->find($this->sourceId);

        if (! $source || ! $source->tenant || ! $source->is_active) {
            return;
        }

        $context->withTenant($source->tenant, function () use ($importer, $source) {
            $importer->sync($source, $source->tenant, $this->trigger);
        });
    }

    /** A sync that died (not one the importer reported): the source carries the reason, and the trail records it. */
    public function failed(?Throwable $e): void
    {
        $source = SheetSource::withoutGlobalScopes()->find($this->sourceId);

        $source?->forceFill(['last_error' => 'The last sync did not finish. It will try again at the next round.'])->saveQuietly();

        JobFailures::record($source?->tenant_id, 'SyncSheetSource', $e, $source);
    }
}
