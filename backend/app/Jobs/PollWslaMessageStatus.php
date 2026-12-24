<?php

namespace App\Jobs;

use App\Domain\Automation\Recovery;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WslaWhatsappProvider;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks WSLA whether a message really arrived.
 *
 * A 200 from `send/*` only means WSLA handed the message to Meta. WSLA offers
 * `message-status` for the rest, so after a send we ask: ten seconds later,
 * then a minute, five minutes, half an hour and six hours — the last two are
 * for "read", which a customer may take hours to produce. It stops at the first
 * terminal answer (read or failed) or when the schedule runs out.
 *
 * `hasStatus = false` means Meta has not answered yet; that is a reason to ask
 * again, never a failure.
 */
class PollWslaMessageStatus implements ShouldQueue
{
    use Queueable;

    /** Seconds after the previous question, indexed by attempt number. */
    public const SCHEDULE = [1 => 10, 2 => 60, 3 => 300, 4 => 1800, 5 => 21600];

    public function __construct(public int $messageId, public int $attempt = 1) {}

    /** Start following a message — a no-op for any provider but WSLA. */
    public static function begin(LeadMessage $message): void
    {
        if ($message->provider === 'wsla' && filled($message->provider_message_id)) {
            self::dispatch($message->id, 1)->delay(self::SCHEDULE[1]);
        }
    }

    public function handle(WhatsappManager $manager, WslaWhatsappProvider $wsla, TenantContext $tenants): void
    {
        $message = LeadMessage::withoutGlobalScopes()->find($this->messageId);

        if (! $message || $message->status->isTerminal() || $message->status === MessageStatus::Read) {
            return;
        }

        // A queue worker has no request, so the tenant scope fails closed: the
        // lead is read without it and the tenant is set from the lead.
        $lead = Lead::withoutGlobalScopes()->find($message->lead_id);

        if (! $lead) {
            return;
        }

        $tenants->withTenant($lead->tenant, function () use ($manager, $wsla, $message) {
            // Asked of the connection that sent the message. If that one is gone (or is another workspace's, which the
            // tenant scope makes invisible) the question is dropped; it is never put to whichever connection is current.
            $integration = $manager->integrationFor($message);

            if (! $integration || ! $manager->usesWsla($integration)) {
                return;
            }

            $answer = $wsla->messageStatus($integration, (string) $message->provider_message_id);

            // A refused token does not heal by asking again.
            if (! $answer['ok'] && in_array($answer['error'] ?? '', ['401', '403', 'not_configured'], true)) {
                return;
            }

            if ($answer['ok'] && $answer['has_status']) {
                if ($this->apply($message, $answer)) {
                    return;
                }
            }

            $this->again();
        });
    }

    /** @return bool true when there is nothing more to ask */
    private function apply(LeadMessage $message, array $answer): bool
    {
        switch ($answer['status']) {
            case 'delivered':
                $message->advanceStatus(MessageStatus::Delivered);

                return false;

            case 'read':
                $message->advanceStatus(MessageStatus::Read);

                return true;

            case 'failed':
                // WSLA passes Meta's own reason through; it is shown to the team.
                $message->forceFill([
                    'failure_code' => Str::limit((string) ($answer['error_code'] ?? 'unknown'), 60, ''),
                    'failure_reason' => Str::limit((string) ($answer['reason'] ?? 'Delivery failed.'), 400),
                ])->save();

                $message->advanceStatus(MessageStatus::Failed);

                // An automated message that did not arrive: the other channel, else a person.
                app(Recovery::class)->afterDeliveryFailure($message->refresh());

                return true;

            default: // accepted, sent: still on its way
                return false;
        }
    }

    private function again(): void
    {
        $next = $this->attempt + 1;

        if (isset(self::SCHEDULE[$next])) {
            self::dispatch($this->messageId, $next)->delay(self::SCHEDULE[$next]);
        }
    }

    /**
     * The message may well have arrived; what is lost is the answer. Its status is left as it was — guessing "failed" for a
     * message that was delivered would send a second one — and the trail records that following it stopped.
     */
    public function failed(?Throwable $e): void
    {
        $message = LeadMessage::withoutGlobalScopes()->find($this->messageId);

        JobFailures::record($message?->tenant_id, 'PollWslaMessageStatus', $e, $message, ['attempt' => $this->attempt]);
    }
}
