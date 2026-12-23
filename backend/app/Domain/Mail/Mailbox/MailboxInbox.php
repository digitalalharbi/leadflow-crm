<?php

namespace App\Domain\Mail\Mailbox;

use App\Domain\Mail\BounceRecorder;
use App\Domain\Mail\DeliveryReport;
use App\Domain\Mail\InboundEmailRecorder;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reading the workspace's connected mailbox for customers' replies and writing them into the lead's conversation.
 *
 * Read-only and narrow by design:
 *   - only the inbox, only what arrived after the connection was made (`inbound_cursor`); the mailbox's history is
 *     somebody's private mail and is never imported;
 *   - nothing is marked read, moved or deleted (the Gmail grant cannot, the Graph one is never asked to);
 *   - a message is kept only when its sender is a lead of THIS workspace. Everything else is left unread by us and
 *     forgotten: no row, no log of its content;
 *   - the provider's own message id is the key, so an overlapping sync or a retry writes nothing twice.
 *
 * Must run inside the workspace's context: the lead lookup is tenant-scoped, and that is the isolation.
 */
class MailboxInbox
{
    /** Pages of fifty read per run: a mailbox that has been silent for a day is caught up in a few runs, not one long one. */
    private const PAGES = 4;

    public function __construct(private MailboxTokens $tokens, private InboundEmailRecorder $recorder, private BounceRecorder $bounces) {}

    /**
     * @return array{looked:int, recorded:int, duplicate:int, unmatched:int, skipped:int, bounced:int, failed:?string}
     */
    public function sync(Integration $connection): array
    {
        $result = ['looked' => 0, 'recorded' => 0, 'duplicate' => 0, 'unmatched' => 0, 'skipped' => 0, 'bounced' => 0, 'failed' => null];
        $provider = Mailbox::providerOf($connection);
        $since = Carbon::parse((string) ($connection->config['inbound_cursor'] ?? now()->toIso8601String()));
        $address = strtolower((string) ($connection->config['address'] ?? ''));

        try {
            $fetched = $provider === Mailbox::OUTLOOK ? $this->fromGraph($connection, $since) : $this->fromGmail($connection, $since);
        } catch (MailboxReadFailed $e) {
            return $this->failed($connection, $result, $e->reason);
        } catch (\Throwable $e) {
            Log::warning('mailbox.sync_failed', ['integration' => $connection->uuid, 'exception' => $e::class]);

            return $this->failed($connection, $result, 'sync_failed');
        }

        $latest = $since;

        foreach ($fetched as $message) {
            $result['looked']++;
            $latest = $message['received_at']->greaterThan($latest) ? $message['received_at'] : $latest;

            // A mail system telling us an address is dead: recorded against the email we sent it and its lead, never answered.
            if ($message['bounce'] && ($report = DeliveryReport::parse($message['notice'])) !== null) {
                $outcome = $this->bounces->recordInWorkspace($report['email'], $report['reason'], $message['original_ids'], $connection->id);
                $result[$outcome === 'bounces' ? 'bounced' : ($outcome === 'duplicate' ? 'duplicate' : 'unmatched')]++;

                continue;
            }

            if ($message['auto'] || $message['from'] === '' || $message['from'] === $address) {
                $result['skipped']++;

                continue;
            }

            $lead = $this->lead($message);

            if ($lead === null) {
                $result['unmatched']++;

                continue;
            }

            $outcome = $this->recorder->record($lead, $provider, $message['id'], $message['subject'], $message['body'], $connection->id);
            $result[$outcome]++;
        }

        $connection->forceFill([
            'config' => array_merge($connection->config ?? [], ['inbound_cursor' => $latest->toIso8601String()]),
            'last_synced_at' => now(),
            'last_error' => $connection->status === Integration::CONNECTED ? null : $connection->last_error,
            'consecutive_failures' => 0,
            'next_attempt_at' => null,
            'leads_received' => (int) $connection->leads_received + $result['recorded'],
        ])->save();

        return $result;
    }

    /**
     * The lead a sender is, in this workspace only.
     *
     * By the sender's address, never by a header alone: a stranger who knows an old Message-ID must not be able to
     * write into somebody's lead. When two leads share the address, the thread decides, then whoever was written to
     * last.
     *
     * @param  array<string,mixed>  $message
     */
    private function lead(array $message): ?Lead
    {
        $candidates = Lead::query()->whereRaw('lower(email) = ?', [$message['from']])->get();

        // Taken again on its own: the scoring a reply triggers loads relations, and a model out of a list may not.
        $chosen = $this->choose($candidates, $message);

        return $chosen === null ? null : Lead::find($chosen->id);
    }

    /** @param  Collection<int,Lead>  $candidates */
    private function choose($candidates, array $message): ?Lead
    {
        if ($candidates->count() <= 1) {
            return $candidates->first();
        }

        $refs = array_values(array_filter($message['references']));
        $threaded = $refs === [] ? null : LeadMessage::where('channel', MessageChannel::Email->value)
            ->where('direction', MessageDirection::Outbound->value)
            ->whereIn('provider_message_id', $refs)
            ->whereIn('lead_id', $candidates->pluck('id'))
            ->latest('id')->value('lead_id');

        return $candidates->firstWhere('id', $threaded)
            ?? $candidates->sortByDesc(fn (Lead $l) => $l->last_contact_at?->timestamp ?? 0)->first();
    }

    /** @param  array{looked:int, recorded:int, duplicate:int, unmatched:int, skipped:int, bounced:int, failed:?string}  $result */
    private function failed(Integration $connection, array $result, string $reason): array
    {
        $failures = (int) $connection->consecutive_failures + 1;

        // A withdrawn grant is the person's to fix and is already marked by the token layer; anything else is retried later.
        if (in_array($reason, Mailbox::RECONNECT_REASONS, true)) {
            $connection->forceFill(['status' => Integration::ERROR, 'last_error' => $reason])->save();
        } else {
            $connection->forceFill([
                'last_error' => $reason,
                'consecutive_failures' => $failures,
                'next_attempt_at' => now()->addMinutes(Integration::backoffMinutes($failures)),
            ])->save();
        }

        $result['failed'] = $reason;

        return $result;
    }

    // -------------------------------------------------------------------- Gmail

    /** @return list<array<string,mixed>> */
    private function fromGmail(Integration $connection, Carbon $since): array
    {
        $out = [];
        $page = null;

        for ($i = 0; $i < self::PAGES; $i++) {
            $list = $this->call($connection, fn (string $t) => Http::withToken($t)->acceptJson()->timeout(20)->get('https://gmail.googleapis.com/gmail/v1/users/me/messages', array_filter([
                // One second earlier than the cursor: the boundary second is read twice, never skipped. The id key makes that free.
                'q' => 'in:inbox -from:me after:'.max(0, $since->timestamp - 1),
                'maxResults' => 50,
                'pageToken' => $page,
            ])));

            $ids = collect((array) $list->json('messages', []))->pluck('id')->filter()->values();

            // What is already written is not fetched again.
            $known = LeadMessage::where('provider', Mailbox::GMAIL)->whereIn('provider_message_id', $ids)->pluck('provider_message_id')->all();

            foreach ($ids->diff($known) as $id) {
                $full = $this->call($connection, fn (string $t) => Http::withToken($t)->acceptJson()->timeout(20)->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$id}", ['format' => 'full']));
                $out[] = $this->gmailMessage((array) $full->json());
            }

            $page = $list->json('nextPageToken');

            if (! $page) {
                break;
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function gmailMessage(array $m): array
    {
        $headers = [];

        foreach ((array) ($m['payload']['headers'] ?? []) as $h) {
            $headers[strtolower((string) ($h['name'] ?? ''))] = (string) ($h['value'] ?? '');
        }

        $text = $this->gmailPart((array) ($m['payload'] ?? []), 'text/plain');

        if ($text === '') {
            $text = ReplyText::fromHtml($this->gmailPart((array) ($m['payload'] ?? []), 'text/html'));
        }

        // The whole notice, read only when it came from a mail system: nothing of a person's mail is gathered here.
        $notice = $this->isMailSystem($headers) ? $this->gmailEverything((array) ($m['payload'] ?? [])) : '';

        return $this->shape(
            (string) ($m['id'] ?? ''),
            $headers,
            $text,
            Carbon::createFromTimestampMs((int) ($m['internalDate'] ?? now()->getTimestampMs())),
            $notice,
        );
    }

    /** Every part of a notice as text, with the headers of the original message it carries (that is where its Message-ID is). */
    private function gmailEverything(array $part): string
    {
        $out = '';

        foreach ((array) ($part['headers'] ?? []) as $h) {
            $out .= ($h['name'] ?? '').': '.($h['value'] ?? '')."\n";
        }

        $mime = (string) ($part['mimeType'] ?? '');

        if (filled($part['body']['data'] ?? null) && (str_starts_with($mime, 'text/') || str_starts_with($mime, 'message/'))) {
            $text = (string) base64_decode(strtr((string) $part['body']['data'], '-_', '+/'));
            $out .= ($mime === 'text/html' ? ReplyText::fromHtml($text) : $text)."\n";
        }

        foreach ((array) ($part['parts'] ?? []) as $child) {
            $out .= $this->gmailEverything((array) $child);
        }

        return $out;
    }

    private function gmailPart(array $part, string $mime): string
    {
        if (($part['mimeType'] ?? '') === $mime && filled($part['body']['data'] ?? null)) {
            return (string) base64_decode(strtr((string) $part['body']['data'], '-_', '+/'));
        }

        foreach ((array) ($part['parts'] ?? []) as $child) {
            $found = $this->gmailPart((array) $child, $mime);

            if ($found !== '') {
                return $found;
            }
        }

        return '';
    }

    // -------------------------------------------------------------------- Graph

    /** @return list<array<string,mixed>> */
    private function fromGraph(Integration $connection, Carbon $since): array
    {
        $out = [];
        $url = 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages';
        $query = [
            '$filter' => 'receivedDateTime ge '.$since->copy()->subSecond()->utc()->format('Y-m-d\TH:i:s\Z'),
            '$orderby' => 'receivedDateTime asc',
            '$top' => 50,
            '$select' => 'id,subject,from,receivedDateTime,uniqueBody,body,internetMessageId,internetMessageHeaders',
        ];

        for ($i = 0; $i < self::PAGES && $url; $i++) {
            $page = $this->call($connection, fn (string $t) => Http::withToken($t)->acceptJson()
                ->withHeaders(['Prefer' => 'outlook.body-content-type="text"'])->timeout(20)->get($url, $query));

            foreach ((array) $page->json('value', []) as $m) {
                $headers = [];

                foreach ((array) ($m['internetMessageHeaders'] ?? []) as $h) {
                    $headers[strtolower((string) ($h['name'] ?? ''))] = (string) ($h['value'] ?? '');
                }

                $headers['from'] = (string) ($m['from']['emailAddress']['address'] ?? '');
                $headers['subject'] = (string) ($m['subject'] ?? '');
                $headers['message-id'] = $headers['message-id'] ?? (string) ($m['internetMessageId'] ?? '');
                $body = (string) ($m['uniqueBody']['content'] ?? $m['body']['content'] ?? '');
                $isHtml = strtolower((string) ($m['uniqueBody']['contentType'] ?? $m['body']['contentType'] ?? 'text')) === 'html';

                $text = $isHtml ? ReplyText::fromHtml($body) : $body;
                $notice = '';

                if ($this->isMailSystem($headers)) {
                    foreach ((array) ($m['internetMessageHeaders'] ?? []) as $h) {
                        $notice .= ($h['name'] ?? '').': '.($h['value'] ?? '')."\n";
                    }

                    $notice .= $text;
                }

                $out[] = $this->shape((string) ($m['id'] ?? ''), $headers, $text, Carbon::parse((string) ($m['receivedDateTime'] ?? now())), $notice);
            }

            // The next page carries the whole query already.
            $url = $page->json('@odata.nextLink');
            $query = [];
        }

        return $out;
    }

    // ------------------------------------------------------------------- shared

    /** @param  array<string,string>  $headers  lower-cased header name => value */
    private function shape(string $id, array $headers, string $text, Carbon $at, string $notice = ''): array
    {
        $from = strtolower(trim((string) (preg_match('/<([^>]+)>/', $headers['from'] ?? '', $m) ? $m[1] : ($headers['from'] ?? ''))));
        $auto = strtolower($headers['auto-submitted'] ?? 'no') !== 'no'
            || in_array(strtolower($headers['precedence'] ?? ''), ['bulk', 'junk', 'list'], true)
            || isset($headers['list-id'])
            || preg_match('/^(mailer-daemon|postmaster)@/', $from) === 1;

        return [
            'id' => $id,
            'from' => filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : '',
            'subject' => (string) ($headers['subject'] ?? ''),
            'body' => ReplyText::of($text),
            'references' => array_values(array_filter(array_map(fn (string $r) => trim($r, '<> '), preg_split('/[\s,]+/', trim(($headers['in-reply-to'] ?? '').' '.($headers['references'] ?? ''))) ?: []))),
            'received_at' => $at,
            'auto' => $auto,
            'bounce' => $notice !== '',
            'notice' => $notice,
            // The ids a bounce can name its original by: its own references, and the Message-ID lines of the original it carries.
            'original_ids' => $notice === '' ? [] : array_values(array_unique(array_merge(
                array_values(array_filter(array_map(fn (string $r) => trim($r, '<> '), preg_split('/[\s,]+/', trim(($headers['in-reply-to'] ?? '').' '.($headers['references'] ?? ''))) ?: []))),
                preg_match_all('/^Message-ID:\s*<?([^\s<>]+@[^\s<>]+)>?/im', $notice, $ids) ? $ids[1] : [],
            ))),
        ];
    }

    /** Whether the sender is a mail system rather than a person: the only senders whose mail is read as a delivery notice. */
    private function isMailSystem(array $headers): bool
    {
        $from = strtolower((string) ($headers['from'] ?? ''));

        return preg_match('/(mailer-daemon|postmaster|microsoftexchange[0-9a-f]*)@/', $from) === 1
            || str_contains(strtolower((string) ($headers['content-type'] ?? '')), 'delivery-status')
            || isset($headers['x-failed-recipients']);
    }

    /** A request with a good token; a refusal becomes a reason the sync can record. */
    private function call(Integration $connection, callable $do): Response
    {
        $response = $this->tokens->call($connection, $do);

        if ($response === null) {
            throw new MailboxReadFailed($connection->last_error ?: 'token_unavailable');
        }

        if ($response->failed()) {
            throw new MailboxReadFailed(match (true) {
                $response->status() === 401 => 'reauth_required',
                $response->status() === 403 && ! str_contains(strtolower($response->body()), 'ratelimit') => 'insufficient_scope',
                default => 'sync_failed',
            });
        }

        return $response;
    }
}
