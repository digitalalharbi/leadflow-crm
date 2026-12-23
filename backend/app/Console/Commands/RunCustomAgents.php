<?php

namespace App\Console\Commands;

use App\Domain\Agents\Custom\CustomAgentGuardrails;
use App\Domain\Agents\Custom\CustomAgentRunner;
use App\Models\CustomAgent;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Every few minutes: run the agents workspaces wrote that are due or whose condition holds. Paused ones never run. */
class RunCustomAgents extends Command
{
    protected $signature = 'leadflow:run-custom-agents {--tenant= : only this tenant slug}';

    protected $description = 'Run the custom agents that are due';

    public function handle(CustomAgentRunner $runner, TenantContext $context): int
    {
        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))
            ->with('settings')
            ->get());

        $ran = 0;

        foreach ($tenants as $tenant) {
            try {
                $context->withTenant($tenant, function () use ($runner, $tenant, &$ran) {
                    $now = CarbonImmutable::now($tenant->settings?->timezone ?: 'Asia/Riyadh');

                    foreach (CustomAgent::query()->where('is_paused', false)->whereIn('trigger', ['schedule', 'condition'])->get() as $agent) {
                        // A failed unattended run waits on its own short clock, ahead of the schedule.
                        if ($agent->retry_at !== null && $agent->retry_at->lte(now())) {
                            $runner->run($agent, 'retry');
                            $ran++;

                            continue;
                        }

                        if ($agent->retry_at !== null) {
                            continue;
                        }

                        $go = $agent->trigger === 'schedule'
                            ? CustomAgentGuardrails::due($agent, $now)
                            : ($agent->last_run_at === null || $agent->last_run_at->lte(now()->subMinutes(CustomAgentGuardrails::CONDITION_GAP_MINUTES))) && Cache::add("custom-agent-check:{$agent->id}", 1, 1800) && $runner->conditionHolds($agent);

                        if ($go) {
                            $runner->run($agent, $agent->trigger);
                            $ran++;
                        }
                    }
                });
            } catch (Throwable $e) {
                $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                report($e);
            }
        }

        $this->info("Ran {$ran} custom agent(s).");

        return self::SUCCESS;
    }
}
