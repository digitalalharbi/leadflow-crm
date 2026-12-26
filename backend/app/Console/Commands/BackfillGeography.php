<?php

namespace App\Console\Commands;

use App\Domain\Leads\LeadCountry;
use App\Models\Lead;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Fill the country of existing leads from the phone's international prefix, only where no country was recorded. Dry run unless --apply.
 *
 * Batched by id and one tenant at a time; a lead that already has a country (stated or inferred) is never touched, and the answer is
 * marked `phone_prefix_inferred` so a report can tell a hint from a statement. Idempotent: a second run finds nothing to do.
 *
 * `--undo` reverses it: leads the backfill marked (`geo_backfilled_at`) and whose answer is still that guess lose country, source and precision;
 * a lead whose guess was since replaced by a statement keeps the statement and only loses the marker. Dry run unless --apply.
 */
class BackfillGeography extends Command
{
    protected $signature = 'leadflow:backfill-geography
        {--tenant= : only this tenant slug}
        {--batch=500 : leads per batch}
        {--undo : take back what an earlier backfill wrote (only the guesses it marked, never a statement)}
        {--apply : write the changes; without it nothing is written}';

    protected $description = 'Infer the country of leads without one from their phone prefix (dry run by default)';

    public function handle(TenantContext $context): int
    {
        $apply = (bool) $this->option('apply');
        $batch = max(1, min(5000, (int) $this->option('batch')));
        $this->info($apply ? 'APPLY: changes will be written.' : 'DRY RUN: nothing is written. Add --apply to write.');

        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get());

        if ($this->option('undo')) {
            return $this->undo($context, $tenants, $apply, $batch);
        }

        foreach ($tenants as $tenant) {
            $context->withTenant($tenant, function () use ($tenant, $apply, $batch) {
                $scanned = 0;
                $filled = 0;

                Lead::query()->withTrashed()->whereNull('country')->whereNotNull('phone_normalized')->chunkById($batch, function ($leads) use ($apply, &$scanned, &$filled) {
                    foreach ($leads as $lead) {
                        $scanned++;
                        $found = LeadCountry::resolve(null, 'stated_source', $lead->phone_normalized, $lead->region, $lead->city);

                        if ($found === null) {
                            continue;
                        }

                        $filled++;

                        if ($apply) {
                            // Quietly: a backfill is not an edit anybody made, so no rule, audit row or timestamp moves.
                            $lead->forceFill($found + ['geo_backfilled_at' => now()])->saveQuietly(['timestamps' => false]);
                        }
                    }
                });

                $this->line("{$tenant->slug}: scanned {$scanned}, ".($apply ? 'filled' : 'would fill')." {$filled}");
            });
        }

        return self::SUCCESS;
    }

    /** @param  iterable<Tenant>  $tenants */
    private function undo(TenantContext $context, iterable $tenants, bool $apply, int $batch): int
    {
        foreach ($tenants as $tenant) {
            $context->withTenant($tenant, function () use ($tenant, $apply, $batch) {
                $cleared = 0;
                $kept = 0;

                Lead::query()->withTrashed()->whereNotNull('geo_backfilled_at')->chunkById($batch, function ($leads) use ($apply, &$cleared, &$kept) {
                    foreach ($leads as $lead) {
                        $stillGuess = $lead->geo_source === 'phone_prefix_inferred';
                        $stillGuess ? $cleared++ : $kept++;

                        if ($apply) {
                            $lead->forceFill($stillGuess
                                ? ['country' => null, 'geo_source' => null, 'geo_precision' => null, 'geo_backfilled_at' => null]
                                : ['geo_backfilled_at' => null])->saveQuietly(['timestamps' => false]);
                        }
                    }
                }, 'id');

                $this->line("{$tenant->slug}: ".($apply ? 'undone' : 'would undo')." {$cleared}, statements kept {$kept}");
            });
        }

        return self::SUCCESS;
    }
}
