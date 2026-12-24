<?php

namespace App\Console\Commands;

use App\Domain\Conversions\OutcomeGate;
use App\Jobs\SendConversionExport;
use App\Models\ConversionExport;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Pushes queued conversions at the platforms.
 *
 * Runs on a schedule rather than only on the outcome, because the interesting
 * case is the backlog: a workspace that wins deals for a month and then
 * connects its ad account should see that month uploaded, not discover that
 * every conversion was dropped because the integration did not exist yet.
 */
class SweepConversionExports extends Command
{
    protected $signature = 'leadflow:sweep-conversions {--limit=200}';

    protected $description = 'Send queued offline conversions to the ad platforms';

    public function handle(): int
    {
        // A worker that died mid-send leaves `sending` behind. The platform dedupes on the stable event id, so
        // putting it back in the queue cannot make a conversion count twice.
        ConversionExport::withoutGlobalScopes()->where('status', ConversionExport::SENDING)
            ->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => ConversionExport::PENDING]);

        // A platform switched on after outcomes were recorded: bring what waited for it forward, workspace by workspace.
        foreach (ConversionExport::withoutGlobalScopes()->where('status', ConversionExport::AWAITING_APPROVAL)->distinct()->pluck('tenant_id') as $tenantId) {
            $tenant = Tenant::query()->find($tenantId);
            $tenant && app(TenantContext::class)->withTenant($tenant, fn () => OutcomeGate::promoteWaiting());
        }

        $pending = ConversionExport::withoutGlobalScopes()
            ->sendable()
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->pluck('id');

        foreach ($pending as $id) {
            SendConversionExport::dispatch($id);
        }

        $this->info("Queued {$pending->count()} conversion(s) for upload.");

        return self::SUCCESS;
    }
}
