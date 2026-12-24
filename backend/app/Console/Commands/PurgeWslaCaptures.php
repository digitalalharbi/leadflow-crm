<?php

namespace App\Console\Commands;

use App\Models\WhatsappEvent;
use App\Models\WslaEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Short retention for what WSLA's webhook sent. A capture is already scrubbed, and it still does not outlive the live test it
 * exists for: hours. Runs hourly.
 */
class PurgeWslaCaptures extends Command
{
    protected $signature = 'wsla:purge-captures {--dry-run : Report what would go without removing it}';

    protected $description = 'Removes WSLA webhook captures past their short retention, and the text of long-unplaced messages.';

    public function handle(): int
    {
        $hours = max(1, (int) config('retention.wsla_capture_hours'));
        $captures = WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)
            ->where('created_at', '<', Carbon::now()->subHours($hours));

        $waiting = WslaEvent::withoutGlobalScopes()->where('outcome', WslaEvent::NEEDS_ASSIGNMENT)->whereNotNull('body')
            ->where('created_at', '<', Carbon::now()->subDays(max(1, (int) config('retention.wsla_waiting_days'))));

        $this->line(sprintf('%s %d captures older than %d hours, %d waiting texts', $this->option('dry-run') ? 'would purge' : 'purged', (clone $captures)->count(), $hours, (clone $waiting)->count()));

        if (! $this->option('dry-run')) {
            $captures->delete();
            $waiting->update(['body' => null]);
        }

        return self::SUCCESS;
    }
}
