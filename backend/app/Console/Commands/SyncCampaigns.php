<?php

namespace App\Console\Commands;

use App\Domain\Campaigns\CampaignResolver;
use App\Domain\Campaigns\CampaignSyncer;
use App\Domain\Campaigns\LeadRelinker;
use App\Models\AdConnection;
use App\Models\Lead;
use App\Models\Tenant;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * Hourly: read every connected ad account into the campaign tables, then link
 * any lead that has not yet been tied to its campaign.
 */
class SyncCampaigns extends Command
{
    protected $signature = 'leadflow:sync-campaigns
        {--tenant= : only this tenant slug}
        {--days=7 : how many days of metrics to re-read}';

    protected $description = 'Sync ad accounts, campaigns and metrics, and attribute leads to campaigns';

    public function handle(CampaignSyncer $syncer, CampaignResolver $resolver, LeadRelinker $relinker, AuditLogger $audit, TenantContext $context): int
    {
        $broken = 0;
        $linked = 0;

        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))
            ->get());

        foreach ($tenants as $tenant) {
            try {
                $context->withTenant($tenant, function () use ($syncer, $resolver, $relinker, $audit, &$broken, &$linked, $tenant) {
                    foreach (AdConnection::active() as $integration) {
                        $result = $syncer->sync($integration, (int) $this->option('days'));

                        if ($result['error'] !== null) {
                            $broken++;
                            $this->warn("{$tenant->slug}/{$integration->provider?->value}: {$result['error']}");
                        }
                    }

                    // Attribution needs no ad account: every lead that carries a
                    // campaign gets its row.
                    Lead::query()->whereNull('campaign_ref_id')
                        ->where(fn ($q) => $q->whereNotNull('campaign_name')->orWhereNotNull('campaign_id'))
                        ->chunkById(200, function ($leads) use ($resolver, &$linked) {
                            foreach ($leads as $lead) {
                                $linked += $resolver->linkLead($lead) ? 1 : 0;
                            }
                        });

                    // What the sync just brought in may be the row an earlier lead's ids were waiting for.
                    $relinked = $relinker->run();

                    if ($relinked['linked'] > 0 || $relinked['conflicts'] > 0) {
                        $audit->logForTenant($tenant->id, 'campaigns.leads_relinked', null, null, $relinked);
                        $this->line("{$tenant->slug}: re-linked {$relinked['linked']} lead(s) ({$relinked['conflicts']} conflict(s) left alone).");
                    }
                });
            } catch (Throwable $e) {
                $broken++;
                $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                report($e);
            }
        }

        $this->info("Attributed {$linked} lead(s) to campaigns.");

        return $broken > 0 ? self::FAILURE : self::SUCCESS;
    }
}
