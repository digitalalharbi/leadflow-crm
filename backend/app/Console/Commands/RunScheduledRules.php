<?php

namespace App\Console\Commands;

use App\Domain\Automation\ScheduledRules;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/** Every few minutes: run whichever scheduled agents are due, in each workspace's own timezone. */
class RunScheduledRules extends Command
{
    protected $signature = 'leadflow:run-scheduled-rules {--tenant= : only this tenant slug}';

    protected $description = 'Run the scheduled automation agents that are due';

    public function handle(ScheduledRules $rules, TenantContext $context): int
    {
        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))
            ->with('settings')
            ->get());

        $acted = 0;

        foreach ($tenants as $tenant) {
            try {
                $context->withTenant($tenant, function () use ($rules, $tenant, &$acted) {
                    $acted += $rules->run($tenant->settings?->timezone ?: 'Asia/Riyadh');
                });
            } catch (Throwable $e) {
                $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                report($e);
            }
        }

        $this->info("Scheduled agents acted on {$acted} lead(s).");

        return self::SUCCESS;
    }
}
