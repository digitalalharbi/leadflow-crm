<?php

namespace App\Http\Controllers;

use App\Domain\Inbox\AutoReplies;
use App\Domain\Mail\BounceRecorder;
use App\Domain\Mail\InboundEmailRecorder;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\WhatsappEvent;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadScoringService;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\Request;

/**
 * The customer's answer, back in the conversation it answers.
 *
 * Whatever the mail provider — Postmark, SendGrid or Mailgun inbound — posts a
 * reply or a bounce here. A reply is matched by the address it was sent to
 * (`reply+<token>@`, unique to one email we sent) or by the email it says it
 * answers (`In-Reply-To`), never by the sender's address alone: the same
 * address can belong to leads in two workspaces, and guessing would put one
 * company's customer in another's inbox.
 *
 * A reply does what a WhatsApp reply does — the journey stops waiting, the
 * score moves, the lead is a person's turn. A bounce marks the address as
 * dead so nothing is sent to it again.
 */
class EmailInboundController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ActivityLogger $activities,
        private readonly LeadScoringService $scoring,
    ) {}

    public function receive(Request $request, string $secret)
    {
        $expected = (string) config('services.email_inbound.secret');

        if ($expected === '' || ! hash_equals($expected, $secret)) {
            $this->countRefusal();

            return ApiResponse::error('not_found', null, 404);
        }

        // Proven sender, empty or unreadable body: counted on the platform's own tally (no workspace to name), still answered 200
        // because a provider retries anything else and an empty body will not improve.
        if ($request->all() === []) {
            try {
                WhatsappEvent::recordRejection(null, null, null, 'email_inbound_malformed');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $events = $this->normalise($request);
        $handled = ['replies' => 0, 'bounces' => 0, 'delivered' => 0, 'unmatched' => 0];

        foreach ($events as $event) {
            if (in_array($event['type'], ['bounce', 'delivered'], true)) {
                app(BounceRecorder::class)->markDelivery($event['email'] ?? null, (string) $event['type']);
            }

            $outcome = match ($event['type']) {
                'bounce' => app(BounceRecorder::class)->record((string) ($event['email'] ?? ''), (string) ($event['reason'] ?? '')),
                'delivered' => 'delivered',
                default => $this->reply($event),
            };
            $handled[$outcome]++;
        }

        // Always a 200 for something we understood: providers retry anything
        // else, and an unmatched reply will not match better the second time.
        return ApiResponse::success($handled);
    }

    /**
     * A refused delivery, counted rather than stored. The path secret is one for the whole platform, so a refusal
     * belongs to no workspace: it is a tally with no workspace, no secret and no message content, read on the
     * platform's service-health board with the other refused deliveries. A failure to count never changes the answer.
     */
    private function countRefusal(): void
    {
        try {
            WhatsappEvent::recordRejection(null, null, null, 'email_inbound_bad_secret');
        } catch (\Throwable) {
            // The answer to the caller is the same either way.
        }
    }

    /**
     * Every provider's shape, as one list of replies and bounces.
     *
     * @return array<int, array{type: string, token?: ?string, in_reply_to?: ?string, message_id?: ?string, from?: ?string, subject?: ?string, body?: ?string, email?: ?string, reason?: ?string}>
     */
    private function normalise(Request $request): array
    {
        $payload = $request->all();

        // SendGrid's event webhook: a JSON array of events.
        if (array_is_list($payload) && $payload !== []) {
            return array_values(array_filter(array_map(fn ($e) => match ($e['event'] ?? null) {
                'bounce', 'dropped' => ['type' => 'bounce', 'email' => $e['email'] ?? null, 'reason' => $e['reason'] ?? null],
                'delivered' => ['type' => 'delivered', 'email' => $e['email'] ?? null],
                default => null,
            }, $payload)));
        }

        // Mailgun's event webhook.
        if (isset($payload['event-data'])) {
            $data = $payload['event-data'];

            return ($data['event'] ?? null) === 'failed' && ($data['severity'] ?? null) === 'permanent'
                ? [['type' => 'bounce', 'email' => $data['recipient'] ?? null, 'reason' => $data['delivery-status']['message'] ?? null]]
                : [];
        }

        if (($payload['RecordType'] ?? null) === 'Delivery') {
            return [['type' => 'delivered', 'email' => $payload['Recipient'] ?? null]];
        }

        // Resend's webhook.
        if (in_array($payload['type'] ?? null, ['email.delivered', 'email.bounced', 'email.complained'], true)) {
            return [['type' => $payload['type'] === 'email.delivered' ? 'delivered' : 'bounce', 'email' => ($payload['data']['to'] ?? [null])[0] ?? null, 'reason' => $payload['data']['bounce']['message'] ?? null]];
        }

        // Postmark's bounce webhook.
        if (($payload['RecordType'] ?? null) === 'Bounce') {
            return [['type' => 'bounce', 'email' => $payload['Email'] ?? null, 'reason' => $payload['Description'] ?? ($payload['Type'] ?? null)]];
        }

        // Inbound mail. Postmark is JSON with capitalised keys; SendGrid and
        // Mailgun post form fields.
        $headers = $this->headers($payload);
        $to = (string) ($payload['OriginalRecipient'] ?? $payload['To'] ?? $payload['recipient'] ?? $payload['to'] ?? '');

        return [[
            'type' => 'reply',
            'token' => $payload['MailboxHash'] ?? $this->tokenFrom($to),
            'in_reply_to' => $headers['in-reply-to'] ?? ($payload['In-Reply-To'] ?? null),
            // The whole thread: a reply to a reply names the first email only here.
            'references' => $headers['references'] ?? ($payload['References'] ?? null),
            'message_id' => $headers['message-id'] ?? ($payload['MessageID'] ?? $payload['Message-Id'] ?? null),
            'from' => $payload['FromFull']['Email'] ?? $payload['From'] ?? $payload['sender'] ?? $payload['from'] ?? null,
            'subject' => $payload['Subject'] ?? $payload['subject'] ?? null,
            // The reply itself, without the quoted thread below it, when the
            // provider has already separated the two.
            'body' => $payload['StrippedTextReply'] ?? $payload['stripped-text'] ?? $payload['TextBody'] ?? $payload['body-plain'] ?? $payload['text'] ?? null,
        ]];
    }

    /** @return array<string, string> lower-cased header name => value */
    private function headers(array $payload): array
    {
        $headers = [];

        foreach ($payload['Headers'] ?? [] as $header) {
            $headers[strtolower((string) ($header['Name'] ?? ''))] = (string) ($header['Value'] ?? '');
        }

        // SendGrid sends the raw header block as one string.
        if (is_string($payload['headers'] ?? null)) {
            foreach (preg_split('/\r?\n/', $payload['headers']) as $line) {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }
            }
        }

        return $headers;
    }

    private function tokenFrom(string $to): ?string
    {
        return preg_match('/reply\+([A-Za-z0-9]{16,64})@/', $to, $m) ? $m[1] : null;
    }

    /** @return 'replies'|'unmatched' */
    private function reply(array $event): string
    {
        $original = $this->original($event);

        if (! $original) {
            return 'unmatched';
        }

        $lead = Lead::withoutGlobalScopes()->find($original->lead_id);

        if (! $lead || ! $lead->tenant) {
            return 'unmatched';
        }

        return $this->context->withTenant($lead->tenant, function () use ($lead, $event) {
            $result = app(InboundEmailRecorder::class)->record($lead, 'email_inbound', $event['message_id'] ?? null, (string) ($event['subject'] ?? ''), (string) ($event['body'] ?? ''));

            // The same reply twice is one reply: nothing more to do, and no second auto-reply.
            if ($result === 'duplicate') {
                return 'replies';
            }

            $inbound = LeadMessage::where('lead_id', $lead->id)
                ->where('provider', 'email_inbound')
                ->where('direction', MessageDirection::Inbound)
                ->latest('id')
                ->first();

            if ($inbound) {
                app(AutoReplies::class)->onInbound($inbound);
            }

            return 'replies';
        });
    }

    /** The email this one answers: by its own reply address first, then by its headers. */
    private function original(array $event): ?LeadMessage
    {
        if (filled($event['token'] ?? null)) {
            $byToken = LeadMessage::withoutGlobalScopes()
                ->where('tracking_token', $event['token'])
                ->where('channel', MessageChannel::Email->value)
                ->first();

            if ($byToken) {
                return $byToken;
            }
        }

        // The email it answers, then any email in the thread: each id is one we sent, so it names its workspace and
        // its lead. The sender's address never decides it.
        $ids = collect([$event['in_reply_to'] ?? '', ...preg_split('/\s+/', trim((string) ($event['references'] ?? ''))) ?: []])
            ->map(fn ($id) => trim((string) $id, '<> '))->filter()->unique()->take(20)->values();

        if ($ids->isEmpty()) {
            return null;
        }

        $found = LeadMessage::withoutGlobalScopes()
            ->whereIn('provider_message_id', $ids->all())
            ->where('channel', MessageChannel::Email->value)
            ->get();

        // The most recent id in the thread wins; ids that belong to different workspaces are not guessed between.
        if ($found->pluck('tenant_id')->unique()->count() > 1) {
            return null;
        }

        return $ids->reverse()->map(fn ($id) => $found->firstWhere('provider_message_id', $id))->filter()->first();
    }

    /** @return 'bounces'|'unmatched' */
    /** What the provider says happened to the last email the product accepted for this address, across its own log. */
}
