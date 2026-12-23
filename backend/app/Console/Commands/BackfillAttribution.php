<?php

namespace App\Console\Commands;

use App\Domain\Tracking\AttributionBackfill;
use App\Domain\Tracking\LeadOrigins;
use App\Models\Lead;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Re-attribute existing leads from what they already stored. Dry run unless --apply is given.
 *
 * Reads each lead's own payload and source events, fills only blank campaign / ad set / ad / form / UTM columns and
 * links the campaign rows. Idempotent, one tenant at a time, no platform is contacted. Leads whose sources
 * carry nothing are left as they are and reported as such: nothing is invented to make a number look better.
 */
class BackfillAttribution extends Command
{
    protected $signature = 'leadflow:backfill-attribution
        {--tenant= : only this tenant slug}
        {--platform= : only this platform (snapchat, meta, tiktok, google_ads, linkedin, x)}
        {--limit=5000 : most leads per tenant}
        {--apply : write the changes; without it nothing is written}';

    protected $description = 'Re-attribute leads from their stored payloads (dry run by default)';

    public function handle(TenantContext $context): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLY: changes will be written.' : 'DRY RUN: nothing is written. Add --apply to write.');

        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get());

        foreach ($tenants as $tenant) {
            $context->withTenant($tenant, function () use ($tenant, $apply) {
                $backfill = app()->make(AttributionBackfill::class);
                $totals = ['scanned' => 0, 'would_fill' => 0, 'leads_filled' => 0, 'linked' => 0, 'no_evidence' => 0];
                $fields = [];

                $backfill->candidates($this->option('platform') ?: null)->orderBy('id')->limit(max(1, (int) $this->option('limit')))
                    ->get()->each(function (Lead $lead) use ($backfill, $apply, &$totals, &$fields) {
                        $totals['scanned']++;
                        $r = $backfill->run($lead, $apply);

                        if ($r['filled'] === [] && ! $r['linked']) {
                            $totals['no_evidence']++;

                            return;
                        }

                        $totals['leads_filled'] += $r['filled'] !== [] ? 1 : 0;
                        $totals['linked'] += $r['linked'] ? 1 : 0;

                        foreach (array_keys($r['filled']) as $field) {
                            $fields[$field] = ($fields[$field] ?? 0) + 1;
                        }
                    });

                $origins = (new LeadOrigins)->build(now()->subYears(5), now());

                $this->line(sprintf(
                    '%s: scanned %d, %s %d lead(s), linked %d, nothing to recover %d | paid with nothing: %d of %d | organic/unknown (not errors): %d',
                    $tenant->slug, $totals['scanned'], $apply ? 'filled' : 'would fill', $totals['leads_filled'], $totals['linked'], $totals['no_evidence'],
                    $origins['paid']['missing'], $origins['paid']['leads'], $origins['classes']['organic'] + $origins['classes']['untraceable'],
                ));

                if ($fields !== []) {
                    ksort($fields);
                    $this->line('  fields: '.collect($fields)->map(fn ($n, $f) => "$f=$n")->implode(', '));
                }
            });
        }

        return self::SUCCESS;
    }
}
