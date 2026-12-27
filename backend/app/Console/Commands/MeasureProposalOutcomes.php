<?php

namespace App\Console\Commands;

use App\Domain\Actions\ProposalOutcomes;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class MeasureProposalOutcomes extends Command
{
    protected $signature = 'leadflow:measure-proposal-outcomes';

    protected $description = 'Read the after-counts of carried-out proposals whose window is complete';

    public function handle(ProposalOutcomes $outcomes, TenantContext $context): int
    {
        $total = 0;

        $context->withoutScope(fn () => Tenant::where('is_active', true)->get())->each(function (Tenant $tenant) use ($outcomes, $context, &$total) {
            try {
                $total += $context->withTenant($tenant, fn () => $outcomes->measureDue());
            } catch (\Throwable $e) {
                $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                report($e);
            }
        });

        $this->info("Outcomes read: {$total}.");

        return self::SUCCESS;
    }
}
