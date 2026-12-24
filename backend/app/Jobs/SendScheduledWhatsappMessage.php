<?php

namespace App\Jobs;

use App\Domain\Messaging\QuietHoursDeferral;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Whatsapp\WhatsappSender;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends a WhatsApp message a rep wrote for a later time.
 *
 * Idempotent on the row: one that is no longer pending (sent, or taken back) is left alone, so a job delivered
 * twice sends once and a cancelled message never goes out.
 */
class SendScheduledWhatsappMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $messageId) {}

    public function handle(WhatsappSender $sender, TenantContext $tenants): void
    {
        // A worker has no request: the scope fails closed, so the row is read unscoped and the tenant set from its lead.
        $message = LeadMessage::withoutGlobalScopes()->find($this->messageId);

        if (! $message || $message->status !== MessageStatus::Pending || $message->scheduled_for === null) {
            return;
        }

        // Early (a worker that ignored the delay): back to waiting for its time.
        if ($message->scheduled_for->isFuture()) {
            // Not on a synchronous queue: it ignores the delay and would run again at once, for ever. The sweep takes it then.
            if (config('queue.default') !== 'sync') {
                self::dispatch($message->id)->delay($message->scheduled_for);
            }

            return;
        }

        $lead = Lead::withoutGlobalScopes()->find($message->lead_id);

        if (! $lead || $lead->trashed() || ! $lead->tenant) {
            return;
        }

        $tenants->withTenant($lead->tenant, function () use ($sender, $message, $lead) {
            // Re-read inside the workspace: the scope now applies, and a cancel that raced this job wins.
            $fresh = LeadMessage::query()->find($message->id);

            if ($fresh && ($until = app(QuietHoursDeferral::class)->deferIfQuiet($fresh, Lead::query()->find($lead->id) ?? $lead))) {
                // Due inside quiet hours: the same row waits for their end, and one job comes back for it.
                if (config('queue.default') !== 'sync') {
                    self::dispatch($fresh->id)->delay($until);
                }

                return;
            }

            if ($fresh) {
                $sender->deliverScheduled($fresh, Lead::query()->find($lead->id) ?? $lead);
            }
        });
    }

    /** A scheduled message that crashed is marked failed with the reason, so the rep sees it did not go rather than that it is still waiting. */
    public function failed(?Throwable $e): void
    {
        $message = LeadMessage::withoutGlobalScopes()->find($this->messageId);

        if ($message && $message->status === MessageStatus::Pending) {
            $message->forceFill(['status' => MessageStatus::Failed, 'failure_reason' => mb_substr(JobFailures::reason($e), 0, 250)])->saveQuietly();
        }

        JobFailures::record($message?->tenant_id, 'SendScheduledWhatsappMessage', $e, $message);
    }
}
