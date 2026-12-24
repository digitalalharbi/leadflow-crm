<?php

namespace App\Console\Commands;

use App\Domain\Attribution\AttributionLedger;
use App\Models\Lead;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Gives existing leads an attribution answer from the evidence already on file. Preview unless --apply is given.
 *
 * Nothing is invented: a lead with nothing documented stays unattributed, with its reason. A run is one id, written on every
 * version it creates, so `--rollback=<run>` removes exactly those and brings back what they replaced. The preview prints
 * the counts by new status and reason, and a few before/after samples (ids only, no contact details).
 */
class EvaluateAttribution extends Command
{
    protected $signature = 'leadflow:attribution-evaluate
        {--tenant= : only this tenant slug}
        {--window= : days a touch may precede the lead (default from config)}
        {--limit=20000 : most leads per tenant}
        {--apply : write the new versions; without it nothing is written}
        {--rollback= : undo one run by its id}';

    protected $description = 'Evaluate lead attribution from stored evidence (preview by default; --rollback=<run> undoes a run)';

    public function handle(TenantContext $context, AttributionLedger $ledger): int
    {
        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get());

        if ($run = $this->option('rollback')) {
            foreach ($tenants as $tenant) {
                $removed = $context->withTenant($tenant, fn () => $ledger->rollback((string) $run));
                $this->line("{$tenant->slug}: rolled back {$removed} version(s) of run {$run}");
            }

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $window = $this->option('window') !== null ? max(1, (int) $this->option('window')) : null;
        $runId = (string) Str::uuid();
        $this->info($apply ? "APPLY: new versions are written (run {$runId})." : 'PREVIEW: nothing is written. Add --apply to write.');

        foreach ($tenants as $tenant) {
            $context->withTenant($tenant, function () use ($tenant, $ledger, $apply, $window, $runId) {
                $by = [];
                $changed = 0;
                $samples = [];

                Lead::query()->reorder()->whereNull('merged_into_id')->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get()
                    ->each(function (Lead $lead) use ($ledger, $apply, $window, $runId, &$by, &$changed, &$samples) {
                        $p = $ledger->preview($lead, $window);
                        $key = $p['after']['status'].($p['after']['reason'] ? ':'.$p['after']['reason'] : '');
                        $by[$key] = ($by[$key] ?? 0) + 1;

                        if (! $p['changes']) {
                            return;
                        }

                        $changed++;
                        count($samples) < 5 && $samples[] = $lead->uuid.' '.json_encode($p['before']).' -> '.json_encode($p['after']);
                        $apply && $ledger->refresh($lead, 'backfill', $runId, $window);
                    });

                ksort($by);
                $this->line("{$tenant->slug}: ".array_sum($by)." leads, {$changed} ".($apply ? 'changed' : 'would change'));
                foreach ($by as $k => $n) {
                    $this->line("  {$k}: {$n}");
                }
                foreach ($samples as $s) {
                    $this->line("  e.g. {$s}");
                }
            });
        }

        return self::SUCCESS;
    }
}
