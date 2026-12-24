<?php

namespace App\Services\Whatsapp\Wsla;

/**
 * The one shape the rest of the system sees. A parser's whole job is to turn WSLA's JSON into this; everything after it (dedupe,
 * mapping to a person, the reply event, notifications, the ledger) is provider-agnostic and never reads WSLA's JSON again.
 *
 * Plain scalars only, so it survives the queue.
 */
final class NormalizedWslaEvent
{
    public function __construct(
        public readonly WslaEventKind $kind,
        /** The provider's id for the message this event is about. Required for every kind except Unknown. */
        public readonly ?string $providerMessageId = null,
        /** The CUSTOMER's number as the provider wrote it (the sender of an incoming message, the recipient of a status or echo). */
        public readonly ?string $contactPhone = null,
        public readonly ?string $body = null,
        public readonly string $messageType = 'text',
        /** sent · delivered · read · failed (status events only). */
        public readonly ?string $status = null,
        public readonly ?string $failureCode = null,
        public readonly ?string $failureReason = null,
        /** The provider id of the message this one answers, when the provider says so: the strongest evidence of which conversation. */
        public readonly ?string $inReplyToMessageId = null,
        /** A provider-supplied referral object, when (and only when) the provider really sends one. */
        public readonly ?array $referral = null,
        /** A message the provider marks as a test or sandbox message. */
        public readonly bool $isTest = false,
        public readonly ?int $occurredAt = null,
    ) {}

    public static function unknown(): self
    {
        return new self(WslaEventKind::Unknown);
    }

    /** Statuses a message can carry; anything else is not a status. */
    public const STATUSES = ['sent', 'delivered', 'read', 'failed'];

    /**
     * Whether this event is complete enough to act on. An incomplete event is quarantined by the pipeline, not repaired.
     */
    public function isActionable(): bool
    {
        return match ($this->kind) {
            WslaEventKind::IncomingMessage => filled($this->providerMessageId) && filled($this->contactPhone),
            WslaEventKind::StatusEvent => filled($this->providerMessageId) && in_array($this->status, self::STATUSES, true),
            WslaEventKind::OutgoingEcho => filled($this->providerMessageId),
            WslaEventKind::Unknown => false,
        };
    }

    /** The key a repeat of this event is recognised by. A status is per (message, state): "delivered" and "read" are different events. */
    public function dedupeKey(): string
    {
        return $this->kind === WslaEventKind::StatusEvent ? $this->providerMessageId.':'.$this->status : (string) $this->providerMessageId;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value, 'provider_message_id' => $this->providerMessageId, 'contact_phone' => $this->contactPhone,
            'body' => $this->body, 'message_type' => $this->messageType, 'status' => $this->status, 'failure_code' => $this->failureCode,
            'failure_reason' => $this->failureReason, 'in_reply_to' => $this->inReplyToMessageId, 'referral' => $this->referral,
            'is_test' => $this->isTest, 'occurred_at' => $this->occurredAt,
        ];
    }

    /** @param  array<string,mixed>  $a */
    public static function fromArray(array $a): self
    {
        return new self(
            WslaEventKind::tryFrom((string) ($a['kind'] ?? '')) ?? WslaEventKind::Unknown,
            $a['provider_message_id'] ?? null, $a['contact_phone'] ?? null, $a['body'] ?? null, (string) ($a['message_type'] ?? 'text'),
            $a['status'] ?? null, $a['failure_code'] ?? null, $a['failure_reason'] ?? null, $a['in_reply_to'] ?? null,
            is_array($a['referral'] ?? null) ? $a['referral'] : null, (bool) ($a['is_test'] ?? false),
            isset($a['occurred_at']) ? (int) $a['occurred_at'] : null,
        );
    }
}
