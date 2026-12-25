<?php

namespace App\Domain\Tracking;

use App\Models\Lead;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Models\WhatsappInboundMessage;
use App\Services\Leads\PhoneNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The inbound-message contract: what a customer's WhatsApp message is, and what it may be tied to.
 *
 * A message is counted once (the provider's own message id is the key). It is tied to a link ONLY by evidence the message
 * itself carries: a reference that really arrived in its text (the link's own, or a landing page's), or the provider's
 * referral object. No evidence means `unattributed` — a conversation is never handed to the last link somebody clicked,
 * because people delete the reference, open the app and write nothing, or write days later.
 */
class WhatsappLedger
{
    /** Silence of this long makes the next message a new conversation. */
    public const CONVERSATION_GAP_HOURS = 24;

    /**
     * @param  array<string,mixed>  $message  the provider's message (id, from, type, text…)
     * @param  array<string,mixed>|null  $referral  the provider's click-to-WhatsApp referral, when it sent one
     * @return array{recorded:bool, row:?WhatsappInboundMessage}
     */
    public function record(string $provider, array $message, ?string $body, ?array $referral, bool $isTest, ?int $integrationId, ?Lead $lead, bool $leadCreated): array
    {
        $id = (string) ($message['id'] ?? '');
        $from = (string) ($message['from'] ?? '');

        if ($id === '' || $from === '') {
            return ['recorded' => false, 'row' => null];
        }

        $at = isset($message['timestamp']) && is_numeric($message['timestamp']) ? Carbon::createFromTimestamp((int) $message['timestamp']) : now();
        // One person is one sender however the provider wrote the number: 0512345678, 966512345678 and +966 51 234 5678 are the same.
        $senderDigits = app(PhoneNormalizer::class)->normalize($from) ?? preg_replace('/\D+/', '', $from);
        $sender = hash_hmac('sha256', preg_replace('/\D+/', '', (string) $senderDigits), (string) config('app.key'));
        $match = $this->match($body, $referral);

        $exists = WhatsappInboundMessage::query()->where('provider', $provider)->where('provider_message_id', $id)->exists();

        if ($exists) {
            return ['recorded' => false, 'row' => null];
        }

        $opens = ! WhatsappInboundMessage::query()->where('sender_key', $sender)->where('is_test', $isTest)
            ->where('received_at', '>', $at->copy()->subHours(self::CONVERSATION_GAP_HOURS))->where('received_at', '<=', $at)->exists();

        try {
            $row = DB::transaction(fn () => WhatsappInboundMessage::create([
                'integration_id' => $integrationId, 'provider' => $provider, 'provider_message_id' => $id, 'sender_key' => $sender,
                'opens_conversation' => $opens, 'message_type' => (string) ($message['type'] ?? 'text'),
                'lead_id' => $lead?->id, 'lead_created' => $leadCreated && $lead !== null,
                'tracking_link_id' => $match['link']?->id, 'attribution_status' => $match['status'], 'attribution_basis' => $match['basis'],
                'reference' => $match['ref'], 'referral' => $match['referral'], 'is_test' => $isTest, 'received_at' => $at,
            ]));
        } catch (QueryException $e) {
            // The same message arrived twice at once: the unique index decided, and the loser is a duplicate, not an error.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return ['recorded' => false, 'row' => null];
            }

            throw $e;
        }

        return ['recorded' => true, 'row' => $row];
    }

    /**
     * @param  array<string,mixed>|null  $referral
     * @return array{link:?TrackingLink, status:string, basis:string, ref:?string, referral:?array<string,mixed>}
     */
    public function match(?string $body, ?array $referral): array
    {
        $none = ['link' => null, 'status' => 'unattributed', 'basis' => 'none', 'ref' => null, 'referral' => null];
        $ref = WhatsappReference::in($body);

        if ($ref !== null) {
            // The reference a link's own opening message carries.
            $link = TrackingLink::query()->where('wa_ref', $ref)->first();

            if ($link !== null) {
                return ['link' => $link, 'status' => 'verified', 'basis' => 'message_ref', 'ref' => $ref, 'referral' => null];
            }

            // The reference a landing page wrote when the visitor tapped its WhatsApp button.
            $click = TrackingEvent::query()->where('event_type', EventType::WhatsappClick->value)->where('meta->ref', $ref)->where('occurred_at', '>=', now()->subDays(30))->latest('id')->first();
            $link = $click?->tracking_link_id ? TrackingLink::query()->find($click->tracking_link_id) : null;

            if ($link !== null) {
                return ['link' => $link, 'status' => 'verified', 'basis' => 'page_ref', 'ref' => $ref, 'referral' => null];
            }
        }

        if (is_array($referral) && $referral !== []) {
            $kept = array_filter(['source_type' => $this->short($referral['source_type'] ?? null), 'source_id' => $this->short($referral['source_id'] ?? null), 'ctwa_clid' => $this->short($referral['ctwa_clid'] ?? null)]);
            $link = $this->linkInUrl((string) ($referral['source_url'] ?? ''));

            // The provider says this chat started from an ad: that is evidence even when no link of ours is in it.
            if ($kept !== [] || $link !== null) {
                return ['link' => $link, 'status' => 'verified', 'basis' => 'provider_referral', 'ref' => $ref, 'referral' => $kept ?: null];
            }
        }

        return ['ref' => $ref] + $none;
    }

    /** A link of this workspace named by its short code inside an address (`…/t/<code>`). */
    private function linkInUrl(string $url): ?TrackingLink
    {
        return preg_match('#/t/([A-Za-z0-9]{6,24})(?:[/?\#]|$)#', $url, $m) === 1 ? TrackingLink::query()->where('token', $m[1])->first() : null;
    }

    private function short(mixed $v): ?string
    {
        return is_scalar($v) && $v !== '' ? mb_substr((string) $v, 0, 64) : null;
    }
}
