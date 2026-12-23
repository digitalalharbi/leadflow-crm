<?php

namespace App\Domain\Repairs;

use App\Models\EmailDelivery;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\DB;

/**
 * Messages that never reached an end:
 *
 *  - an email delivery still "sending" long after the stalled-send sweep should have taken it back;
 *  - an outbound message "pending" for a day with no provider id, so it never left.
 *
 * The repair marks them failed, and only that. It never sends or re-sends anything: after it, the delivery shows its
 * failure and a person decides on the existing retry. A message that carries a provider id is left alone, because the
 * provider has it and the repair cannot know what became of it.
 *
 * The cursor is "e:<id>" through the deliveries and then "m:<id>" through the messages.
 */
class StuckMessageRepair extends RepairKind
{
    private const EMAIL_MINUTES = 60;

    private const MESSAGE_HOURS = 24;

    private const REASON = 'علقت دون أن تغادر — صُحّحت من مركز التصحيح';

    public function key(): string
    {
        return 'stuck_messages';
    }

    private function emails()
    {
        return EmailDelivery::query()->reorder()->where('status', EmailDelivery::SENDING)->where('updated_at', '<', now()->subMinutes(self::EMAIL_MINUTES));
    }

    private function messages()
    {
        return LeadMessage::query()->reorder()->where('direction', 'outbound')->where('status', 'pending')->whereNull('provider_message_id')
            ->where('created_at', '<', now()->subHours(self::MESSAGE_HOURS))
            ->where(fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<', now()->subHours(self::MESSAGE_HOURS)));
    }

    public function scan(?string $cursor, int $limit): array
    {
        [$phase, $after] = $cursor && str_contains($cursor, ':') ? explode(':', $cursor, 2) : ['e', '0'];
        $items = [];
        $next = null;

        if ($phase === 'e') {
            $rows = $this->emails()->where('id', '>', (int) $after)->orderBy('id')->limit($limit)->get();
            $items = $rows->map(fn (EmailDelivery $d) => $this->emailProposal($d))->all();
            $next = $rows->count() === $limit ? 'e:'.$rows->last()->id : 'm:0';
            $after = '0';
            $phase = $rows->count() === $limit ? 'e' : 'm';
        }

        if ($phase === 'm') {
            $rows = $this->messages()->where('id', '>', (int) $after)->orderBy('id')->limit($limit)->get();
            $items = [...$items, ...$rows->map(fn (LeadMessage $m) => $this->messageProposal($m))->all()];
            $next = $rows->count() === $limit ? 'm:'.$rows->last()->id : null;
        }

        return ['items' => $items, 'next' => $next];
    }

    public function find(string $key): ?Proposal
    {
        [$type, $uuid] = array_pad(explode(':', $key, 2), 2, '');

        return match ($type) {
            'e' => ($d = $this->emails()->where('uuid', $uuid)->first()) ? $this->emailProposal($d) : null,
            'm' => ($m = $this->messages()->where('uuid', $uuid)->first()) ? $this->messageProposal($m) : null,
            default => null,
        };
    }

    private function emailProposal(EmailDelivery $d): Proposal
    {
        $edits = [
            ['table' => 'email_deliveries', 'id' => $d->id, 'field' => 'status', 'before' => 'sending', 'after' => 'failed'],
            ['table' => 'email_deliveries', 'id' => $d->id, 'field' => 'failed_at', 'before' => Edits::time($d->failed_at), 'after' => Edits::time(now())],
            ['table' => 'email_deliveries', 'id' => $d->id, 'field' => 'last_error', 'before' => $d->last_error, 'after' => self::REASON],
        ];

        return new Proposal('stuck_messages', 'e:'.$d->uuid, (string) $d->subject, $edits, true, 'email_sending', ['channel' => 'email', 'since' => $d->updated_at?->toIso8601String()]);
    }

    private function messageProposal(LeadMessage $m): Proposal
    {
        $raw = DB::table('lead_messages')->where('id', $m->id)->first(['failed_at', 'failure_code', 'failure_reason']);
        $edits = [
            ['table' => 'lead_messages', 'id' => $m->id, 'field' => 'status', 'before' => 'pending', 'after' => 'failed'],
            ['table' => 'lead_messages', 'id' => $m->id, 'field' => 'failed_at', 'before' => $raw->failed_at, 'after' => Edits::time(now())],
            ['table' => 'lead_messages', 'id' => $m->id, 'field' => 'failure_code', 'before' => $raw->failure_code, 'after' => 'stuck'],
            ['table' => 'lead_messages', 'id' => $m->id, 'field' => 'failure_reason', 'before' => $raw->failure_reason, 'after' => self::REASON],
        ];

        return new Proposal('stuck_messages', 'm:'.$m->uuid, (string) ($m->lead?->full_name ?? $m->channel?->value), $edits, true, 'message_pending', ['channel' => $m->channel?->value, 'since' => $m->created_at?->toIso8601String()]);
    }
}
