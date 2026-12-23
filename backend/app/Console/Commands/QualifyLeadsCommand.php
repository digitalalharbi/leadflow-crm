<?php

namespace App\Console\Commands;

use App\Domain\Qualification\QualificationEngine;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class QualifyLeadsCommand extends Command
{
    protected $signature = 'leadflow:qualify {--tenant= : One workspace by its slug} {--apply : Write the verdicts. Without it nothing is changed} {--limit= : Stop after this many leads per workspace} {--enabled-only : Skip workspaces that have not turned their rules on}';

    protected $description = 'Judge open leads by each workspace\'s own qualification rules. A dry run unless --apply is given; running it twice changes nothing the second time.';

    public function handle(QualificationEngine $engine, TenantContext $context): int
    {
        $apply = (bool) $this->option('apply');
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;

        $tenants = Tenant::query()->where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))
            ->get();

        if ($tenants->isEmpty()) {
            $this->warn('No workspace matched.');

            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            try {
                $result = $context->withTenant($tenant, function () use ($engine, $apply, $limit) {
                    if ($this->option('enabled-only') && ! $engine->profileFor()->is_enabled) {
                        return null;
                    }

                    return $engine->backfill(! $apply, $limit);
                });
            } catch (\Throwable $e) {
                // One workspace's bad data must not stop the others.
                $this->error("{$tenant->slug}: {$e->getMessage()}");
                report($e);

                continue;
            }

            if ($result === null) {
                continue;
            }

            $this->line(sprintf(
                '%s%s: scanned %d, %s %d, skipped %d  %s',
                $apply ? '' : '[dry run] ',
                $tenant->slug,
                $result['scanned'],
                $apply ? 'changed' : 'would change',
                $result['changed'],
                $result['skipped'],
                json_encode($result['by_status']),
            ));
        }

        return self::SUCCESS;
    }
}
