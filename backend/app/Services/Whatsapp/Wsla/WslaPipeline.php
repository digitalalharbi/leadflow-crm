<?php

namespace App\Services\Whatsapp\Wsla;

use App\Domain\Automation\Recovery;
use App\Domain\Contacts\Opportunities;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Tracking\Forms\WhatsappAttribution;
use App\Domain\Tracking\WhatsappLedger;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappInboundMessage;
use App\Models\WslaEvent;
use App\Services\Whatsapp\InboundReplyEffects;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappNumber;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything that happens AFTER a parser has said what a WSLA delivery is. It never reads WSLA's JSON; it only sees a
 * NormalizedWslaEvent, so it is complete, tested and idle until a real parser exists.
 *
 * What it guarantees:
 *  - the workspace comes from the integration that received the delivery, never from anything in the event;
 *  - the same provider message, on the same integration, is processed once (a unique index decides, not a prior SELECT);
 *  - a receipt that arrives late never moves a message backwards, and a receipt or an echo is never a customer's reply;
 *  - a message is tied to a person by their number, and to ONE opportunity only on evidence; a person with opportunities in
 *    different projects and no evidence goes to the "needs assignment" list, never to whichever row comes first;
 *  - the reply event fires once, through the same effects as a Meta Cloud reply.
 */
class WslaPipeline
{
    public function __construct(
        private TenantContext $context,
        private WhatsappNumber $numbers,
        private WhatsappManager $manager,
        private WhatsappLedger $ledger,
        private InboundReplyEffects $effects,
    ) {}

    /** @return 'processed'|'duplicate'|'needs_assignment'|'unmatched'|'echo'|'test'|'status_applied'|'quarantined' */
    public function handle(Integration $integration, NormalizedWslaEvent $event): string
    {
        if (! $event->isActionable()) {
            return 'quarantined';
        }

        $tenant = $this->context->withoutScope(fn () => Tenant::query()->find($integration->tenant_id));

        if ($tenant === null) {
            return 'quarantined';
        }

        return $this->context->withTenant($tenant, fn () => match ($event->kind) {
            WslaEventKind::IncomingMessage => $this->incoming($integration, $event),
            WslaEventKind::StatusEvent => $this->status($integration, $event),
            WslaEventKind::OutgoingEcho => $this->echo($integration, $event),
            default => 'quarantined',
        });
    }

    // ------------------------------------------------------------------ incoming

    private function incoming(Integration $integration, NormalizedWslaEvent $e): string
    {
        $outcome = 'duplicate';

        // The claim and the write share one transaction: a failure rolls the claim back, and the provider's retry is handled
        // properly instead of being answered "already seen" with the customer's message lost.
        DB::transaction(function () use ($integration, $e, &$outcome) {
            $phone = $this->numbers->e164((string) $e->contactPhone);
            $isTest = $e->isTest || ! $this->manager->isLive($integration);

            if (! $this->claim($integration, $e, ['sender_key' => $phone ? $this->senderKey($phone) : null, 'message_type' => $e->messageType, 'is_test' => $isTest])) {
                return;
            }

            // A test or sandbox message is recorded (and labelled) and does nothing else: no lead, no reply, no alert.
            if ($isTest) {
                $this->ledger($integration, $e, null, false, true);
                $this->finish($integration, $e, 'test', 'is_test');
                $outcome = 'test';

                return;
            }

            $this->markReceiveTested($integration);

            [$lead, $reason, $candidates] = $this->place($integration, $e, $phone);

            if ($lead === null && $reason === 'ambiguous') {
                $this->ledger($integration, $e, null, false, false);
                $this->finish($integration, $e, WslaEvent::NEEDS_ASSIGNMENT, 'several_opportunities', ['body' => Str::limit((string) $e->body, 1000, ''), 'candidate_lead_ids' => $candidates]);
                $this->tellManagers($integration);
                $outcome = 'needs_assignment';

                return;
            }

            // A landing page's reference in the text can credit the page, or open a lead where the page is set to.
            $known = $lead !== null;
            $lead = app(WhatsappAttribution::class)->resolve($lead, $phone, $e->body);
            $this->ledger($integration, $e, $lead, ! $known && $lead !== null, false);

            if ($lead === null) {
                $this->finish($integration, $e, 'unmatched', 'no_matching_lead');
                $outcome = 'unmatched';

                return;
            }

            $this->attach($lead, $e);
            $this->finish($integration, $e, 'processed', null, ['lead_id' => $lead->id]);
            $outcome = 'processed';
        });

        return $outcome;
    }

    /** The first real inbound message is the proof the receive path works: the channel state reads it, nothing else writes it. */
    private function markReceiveTested(Integration $integration): void
    {
        $config = $integration->config ?? [];

        if (filled($config['receive_tested_at'] ?? null)) {
            return;
        }

        $integration->forceFill(['config' => $config + ['receive_tested_at' => now()->toIso8601String()]])->save();
    }

    /**
     * The one opportunity this message belongs to, or the reason there is not one.
     *
     * @return array{0:?Lead, 1:?string, 2:list<int>}
     */
    private function place(Integration $integration, NormalizedWslaEvent $e, ?string $phone): array
    {
        if ($phone === null) {
            return [null, 'no_matching_lead', []];
        }

        $people = Lead::query()->where('phone_normalized', $phone)->get();

        if ($people->isEmpty()) {
            return [null, 'no_matching_lead', []];
        }

        // 1. The provider says which of our messages this answers: the strongest evidence there is.
        if ($e->inReplyToMessageId !== null) {
            $sent = LeadMessage::query()->outbound()->where('provider', 'wsla')->where('provider_message_id', $e->inReplyToMessageId)->first();
            // Re-read alone: a row taken out of a list of several is a different model object from a single read.
            $lead = $sent && $people->contains('id', $sent->lead_id) ? Lead::query()->find($sent->lead_id) : null;

            if ($lead !== null) {
                return [$lead, null, []];
            }
        }

        $projects = $people->pluck('project_id')->filter()->unique()->values();

        // One project (or none yet): the same opportunity, the live one first. This is the rule every other arrival uses.
        if ($projects->count() <= 1) {
            return [Opportunities::continuing(Lead::query()->where('phone_normalized', $phone), $projects->first())->first(), null, []];
        }

        // 2. Several projects: only evidence in the message itself may choose between them.
        $link = $this->ledger->match($e->body, $e->referral)['link'] ?? null;

        if ($link?->project_id !== null && $projects->contains($link->project_id)) {
            return [Opportunities::continuing(Lead::query()->where('phone_normalized', $phone), $link->project_id)->first(), null, []];
        }

        // 3. No evidence. It is not the first row's: a person decides.
        return [null, 'ambiguous', $people->pluck('id')->map(fn ($id) => (int) $id)->all()];
    }

    /** Writes the customer's message under the lead, then runs the shared reply effects. */
    private function attach(Lead $lead, NormalizedWslaEvent $e): void
    {
        $last = LeadMessage::query()->where('lead_id', $lead->id)->latest('id')->value('direction');
        $isReply = $last === null || $last === MessageDirection::Outbound || $last === MessageDirection::Outbound->value;

        $inbound = LeadMessage::create([
            'lead_id' => $lead->id,
            'direction' => MessageDirection::Inbound,
            'channel' => MessageChannel::Whatsapp,
            'provider' => 'wsla',
            'provider_message_id' => $e->providerMessageId,
            'message_type' => $e->messageType,
            'body' => $e->body,
            'status' => MessageStatus::Received,
        ]);

        $this->effects->apply($lead, $inbound, $e->body, $isReply);
    }

    // ------------------------------------------------------------------ status and echo

    private function status(Integration $integration, NormalizedWslaEvent $e): string
    {
        if (! $this->claim($integration, $e, ['message_status' => $e->status])) {
            return 'duplicate';
        }

        // OUR message only: a receipt describes something we sent, and an id must never land on a message the customer wrote.
        $message = LeadMessage::query()->outbound()->where('provider', 'wsla')->where('provider_message_id', $e->providerMessageId)->orderBy('id')->first();

        $mapped = match ($e->status) {
            'sent' => MessageStatus::Sent,
            'delivered' => MessageStatus::Delivered,
            'read' => MessageStatus::Read,
            'failed' => MessageStatus::Failed,
            default => null,
        };

        if ($message === null || $mapped === null) {
            $this->finish($integration, $e, 'unmatched', $message === null ? 'unknown_message' : 'unknown_status');

            return 'unmatched';
        }

        $at = $e->occurredAt ? now()->setTimestamp($e->occurredAt) : now();

        if ($mapped === MessageStatus::Failed && ! $message->status->isTerminal()) {
            $message->forceFill([
                'failure_code' => Str::limit((string) ($e->failureCode ?? 'unknown'), 60, ''),
                'failure_reason' => Str::limit((string) ($e->failureReason ?? 'Delivery failed.'), 400),
            ])->save();
        }

        // Never backwards: a late "sent" after "read" only records its time (LeadMessage::advanceStatus).
        $message->advanceStatus($mapped, $at);

        if ($mapped === MessageStatus::Failed) {
            app(Recovery::class)->afterDeliveryFailure($message->refresh());
        }

        $this->finish($integration, $e, 'status_applied', null, ['lead_id' => $message->lead_id]);

        return 'status_applied';
    }

    private function echo(Integration $integration, NormalizedWslaEvent $e): string
    {
        if (! $this->claim($integration, $e)) {
            return 'duplicate';
        }

        // Recorded so it is never mistaken for anything later; it changes no lead, counts as no reply, alerts no one.
        $this->finish($integration, $e, 'echo', null);

        return 'echo';
    }

    // ------------------------------------------------------------------ the needs-assignment list

    /**
     * A person places a waiting message on one of the opportunities it could belong to. Once: the row is taken with a conditional
     * update, so two people pressing the button, or a double click, place it once.
     */
    public function assign(WslaEvent $row, Lead $lead, ?User $by): bool
    {
        $candidates = (array) $row->candidate_lead_ids;

        if ($row->outcome !== WslaEvent::NEEDS_ASSIGNMENT || ! in_array($lead->id, $candidates, true)) {
            return false;
        }

        return (bool) DB::transaction(function () use ($row, $lead, $by) {
            $taken = WslaEvent::query()->whereKey($row->id)->where('outcome', WslaEvent::NEEDS_ASSIGNMENT)->update([
                'outcome' => 'resolved', 'lead_id' => $lead->id, 'resolved_at' => now(), 'resolved_by' => $by?->id, 'body' => null,
            ]);

            if ($taken !== 1) {
                return false;
            }

            $this->attach($lead, new NormalizedWslaEvent(
                WslaEventKind::IncomingMessage, $row->provider_message_id, null, $row->getRawOriginal('body'), $row->message_type ?: 'text',
            ));

            WhatsappInboundMessage::query()->where('provider', 'wsla')->where('provider_message_id', $row->provider_message_id)->whereNull('lead_id')->update(['lead_id' => $lead->id]);

            return true;
        });
    }

    // ------------------------------------------------------------------ the idempotency record

    /**
     * Take ownership of this provider event for this integration, or report that someone already has. The unique index decides:
     * `ON CONFLICT DO NOTHING` because a unique violation would abort the surrounding transaction, and a repeated delivery is
     * ordinary here, not an error.
     *
     * @param  array<string,mixed>  $extra
     */
    private function claim(Integration $integration, NormalizedWslaEvent $e, array $extra = []): bool
    {
        return DB::table('wsla_events')->insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $integration->tenant_id,
            'integration_id' => $integration->id,
            'kind' => $e->kind->value,
            'dedupe_key' => Str::limit($e->dedupeKey(), 190, ''),
            'provider_message_id' => Str::limit((string) $e->providerMessageId, 190, ''),
            'outcome' => 'received',
            'sender_key' => $extra['sender_key'] ?? null,
            'message_type' => $extra['message_type'] ?? null,
            'message_status' => $extra['message_status'] ?? null,
            'is_test' => (bool) ($extra['is_test'] ?? false),
            'occurred_at' => $e->occurredAt ? now()->setTimestamp($e->occurredAt) : null,
            'created_at' => now(),
        ]) === 1;
    }

    /** @param  array<string,mixed>  $extra */
    private function finish(Integration $integration, NormalizedWslaEvent $e, string $outcome, ?string $reason, array $extra = []): void
    {
        $values = ['outcome' => $outcome, 'reason' => $reason];

        if (isset($extra['body'])) {
            $values['body'] = $extra['body'];
        }
        if (isset($extra['candidate_lead_ids'])) {
            $values['candidate_lead_ids'] = json_encode($extra['candidate_lead_ids']);
        }
        if (isset($extra['lead_id'])) {
            $values['lead_id'] = $extra['lead_id'];
        }

        DB::table('wsla_events')->where('tenant_id', $integration->tenant_id)->where('integration_id', $integration->id)
            ->where('kind', $e->kind->value)->where('dedupe_key', Str::limit($e->dedupeKey(), 190, ''))->update($values);
    }

    private function ledger(Integration $integration, NormalizedWslaEvent $e, ?Lead $lead, bool $created, bool $isTest): void
    {
        $this->ledger->record('wsla', [
            'id' => $e->providerMessageId, 'from' => $e->contactPhone, 'type' => $e->messageType, 'timestamp' => $e->occurredAt,
        ], $e->body, $e->referral, $isTest, $integration->id, $lead, $created);
    }

    private function tellManagers(Integration $integration): void
    {
        ImportantAlerts::whatsappNeedsAssignment((int) $integration->tenant_id);
    }

    private function senderKey(string $phone): string
    {
        return hash_hmac('sha256', preg_replace('/\D+/', '', $phone), (string) config('app.key'));
    }
}
