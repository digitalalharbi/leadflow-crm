<?php

namespace App\Console\Commands;

use App\Jobs\RunMessageCampaign;
use App\Models\MessageCampaign;
use Illuminate\Console\Command;

/** Safety net for scheduled email campaigns: starts any whose time has come if its delayed job was lost. */
class SweepScheduledCampaigns extends Command
{
    protected $signature = 'leadflow:sweep-campaigns {--limit=50}';

    protected $description = 'Start scheduled email campaigns whose time has come';

    public function handle(): int
    {
        $due = MessageCampaign::withoutGlobalScopes()
            ->where('status', 'scheduled')->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')->limit((int) $this->option('limit'))->get(['id', 'tenant_id']);

        foreach ($due as $campaign) {
            RunMessageCampaign::dispatch($campaign->id, $campaign->tenant_id);
        }

        $this->info("Started {$due->count()} scheduled campaign(s).");

        return self::SUCCESS;
    }
}
