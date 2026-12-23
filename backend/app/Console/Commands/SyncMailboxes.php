<?php

namespace App\Console\Commands;

use App\Enums\IntegrationProvider;
use App\Jobs\SyncMailbox;
use App\Models\Integration;
use Illuminate\Console\Command;

/**
 * The scheduled pass over every connected Gmail and Outlook mailbox, reading customers' replies.
 *
 * A mailbox that failed is left alone until its back-off ends; one that needs reconnecting is not asked at all.
 */
class SyncMailboxes extends Command
{
    protected $signature = 'leadflow:sync-mailboxes {--integration= : one connection uuid}';

    protected $description = 'Read customer replies from every connected Gmail and Outlook mailbox.';

    public function handle(): int
    {
        $query = Integration::withoutGlobalScopes()
            ->whereIn('provider', [IntegrationProvider::Gmail->value, IntegrationProvider::Outlook->value])
            ->where('is_active', true)
            ->where('status', Integration::CONNECTED);

        if ($uuid = $this->option('integration')) {
            $query->where('uuid', $uuid);
        }

        $count = 0;

        $query->orderBy('id')->chunkById(100, function ($connections) use (&$count) {
            foreach ($connections as $connection) {
                if ($connection->isBackingOff()) {
                    continue;
                }

                SyncMailbox::dispatch($connection->id);
                $count++;
            }
        });

        $this->info($count === 0 ? 'No mailboxes connected.' : "Queued {$count} mailbox sync(s).");

        return self::SUCCESS;
    }
}
