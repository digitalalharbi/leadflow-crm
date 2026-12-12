<?php

namespace App\Console\Commands;

use App\Jobs\ExecuteActionProposal;
use App\Models\ActionProposal;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/** A proposal left "executing" for half an hour has no one coming back for it. */
class SweepStuckProposals extends Command
{
    protected $signature = 'leadflow:sweep-proposals';

    protected $description = 'Mark proposals stuck in execution as failed, for a person to check';

    public function handle(TenantContext $context): int
    {
        $count = $context->withoutScope(fn () => ActionProposal::query()
            ->where('status', ActionProposal::EXECUTING)
            ->where('updated_at', '<', now()->subMinutes(30))
            ->update(['status' => ActionProposal::FAILED, 'error' => ExecuteActionProposal::UNKNOWN_OUTCOME]));

        $this->info("{$count} stuck proposal(s) marked failed.");

        return self::SUCCESS;
    }
}
