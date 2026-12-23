<?php

namespace App\Console\Commands;

use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Jobs\RunInboxAutoReply;
use App\Jobs\SendScheduledWhatsappMessage;
use App\Models\InboxAutoReply;
use App\Models\LeadMessage;
use Illuminate\Console\Command;

/**
 * Finds the timers that were lost: a scheduled WhatsApp message and an auto-reply are each promised for a moment
 * by a delayed job. A flushed queue would leave them waiting for ever. Anything still pending a while after its
 * time goes back on the queue; both jobs check the row again, so asking twice is harmless.
 */
class SweepInboxMessaging extends Command
{
    protected $signature = 'leadflow:sweep-inbox-messaging {--grace=10 : minutes past its time before a step counts as lost}';

    protected $description = 'Put back on the queue scheduled WhatsApp messages and auto-replies whose timer was lost';

    private const BATCH = 300;

    public function handle(): int
    {
        $before = now()->subMinutes(max(1, (int) $this->option('grace')));

        $messages = LeadMessage::withoutGlobalScopes()
            ->where('channel', MessageChannel::Whatsapp->value)
            ->where('status', MessageStatus::Pending->value)
            ->where('scheduled_for', '<=', $before)
            ->orderBy('scheduled_for')->limit(self::BATCH)->pluck('id')
            ->each(fn (int $id) => SendScheduledWhatsappMessage::dispatch($id));

        $replies = InboxAutoReply::withoutGlobalScopes()
            ->where('status', InboxAutoReply::PENDING)
            ->where('run_at', '<=', $before)
            ->orderBy('run_at')->limit(self::BATCH)->pluck('id')
            ->each(fn (int $id) => RunInboxAutoReply::dispatch($id));

        $this->info("{$messages->count()} scheduled message(s) and {$replies->count()} auto-reply(ies) put back on the queue.");

        return self::SUCCESS;
    }
}
