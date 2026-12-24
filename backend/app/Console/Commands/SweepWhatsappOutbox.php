<?php

namespace App\Console\Commands;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Jobs\TransmitWhatsappMessage;
use App\Models\LeadMessage;
use App\Models\Tenant;
use App\Models\WhatsappManualReview;
use App\Services\Whatsapp\UnknownOutcome;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Two things a restart can leave behind in the WhatsApp outbox.
 *
 * 1. A message written down whose job was lost (a flushed queue): put back on the queue. The job claims the row with one
 *    conditional UPDATE, so asking twice sends once.
 * 2. A message claimed and never settled (a worker died between the call and the record): the provider may have taken it.
 *    It is not sent again and not called failed; it becomes a manual review, the same as a timeout.
 */
class SweepWhatsappOutbox extends Command
{
    protected $signature = 'leadflow:sweep-whatsapp-outbox {--grace=10 : minutes before a message counts as lost}';

    protected $description = 'Re-queue lost WhatsApp outbox jobs and turn unfinished claims into manual reviews';

    private const BATCH = 200;

    public function handle(TenantContext $tenants): int
    {
        $before = now()->subMinutes(max(1, (int) $this->option('grace')));

        $requeued = LeadMessage::withoutGlobalScopes()
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('status', MessageStatus::Pending->value)
            ->whereNotNull('idempotency_key')
            ->whereNull('scheduled_for')
            ->whereNull('claimed_at')
            ->whereNull('unknown_outcome_at')
            ->where('attempts', 0)
            ->where('created_at', '<=', $before)
            ->orderBy('id')->limit(self::BATCH)->pluck('id')
            ->each(fn (int $id) => TransmitWhatsappMessage::dispatch($id));

        $stale = LeadMessage::withoutGlobalScopes()
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('status', MessageStatus::Pending->value)
            ->whereNull('unknown_outcome_at')
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<=', $before)
            ->orderBy('id')->limit(self::BATCH)->get();

        foreach ($stale as $message) {
            $tenant = Tenant::query()->find($message->tenant_id);

            if ($tenant) {
                $tenants->withTenant($tenant, fn () => UnknownOutcome::record(
                    $message,
                    'A worker stopped after sending this to the provider and before recording the answer; it may or may not have been sent.',
                    [],
                    WhatsappManualReview::STALE_CLAIM,
                ));
            }
        }

        $this->info("{$requeued->count()} message(s) put back on the queue, {$stale->count()} unfinished claim(s) sent to review.");

        return self::SUCCESS;
    }
}
