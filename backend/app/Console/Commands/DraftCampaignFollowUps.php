<?php

namespace App\Console\Commands;

use App\Domain\Messaging\CampaignFollowUps;
use Illuminate\Console\Command;

/** Writes drafts for follow-up steps that fell due. Sends nothing: each draft waits for a person's approval. */
class DraftCampaignFollowUps extends Command
{
    protected $signature = 'leadflow:draft-campaign-followups';

    protected $description = 'Write draft campaigns for follow-up steps that fell due; a person approves each before it sends';

    public function handle(CampaignFollowUps $followUps): int
    {
        $r = $followUps->run();
        $this->info("Campaign follow-ups: drafted={$r['drafted']} skipped={$r['skipped']}");

        return self::SUCCESS;
    }
}
