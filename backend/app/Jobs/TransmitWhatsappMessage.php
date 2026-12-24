<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Whatsapp\WhatsappSender;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The outbox worker: sends a WhatsApp message that was only written down.
 *
 * Saving a lead, running a rule or asking for a send never calls a provider; it writes a pending row with an
 * idempotency key and dispatches this. One try: whether the provider took the message is decided by what comes back, and
 * a transient failure schedules its own bounded retry. The row is claimed atomically before the call, so a job delivered
 * twice or replayed after a restart sends nothing a second time.
 */
class TransmitWhatsappMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $messageId) {}

    public function handle(WhatsappSender $sender, TenantContext $tenants): void
    {
        $message = LeadMessage::withoutGlobalScopes()->find($this->messageId);

        if (! $message) {
            return;
        }

        // A worker has no request: the scope fails closed, so the lead is read unscoped and the tenant set from it.
        $lead = Lead::withoutGlobalScopes()->find($message->lead_id);

        if (! $lead) {
            return;
        }

        $tenants->withTenant($lead->tenant, fn () => $sender->transmitQueued($message, $lead));
    }

    /**
     * The worker stopped somewhere between claiming and recording. The claim stays on the row, and the sweep turns a
     * claim nobody finished into a review; nothing here guesses "failed" for a message that may have left.
     */
    public function failed(?Throwable $e): void
    {
        $message = LeadMessage::withoutGlobalScopes()->find($this->messageId);

        JobFailures::record($message?->tenant_id, 'TransmitWhatsappMessage', $e, $message);
    }
}
