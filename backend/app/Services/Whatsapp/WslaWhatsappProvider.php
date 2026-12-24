<?php

namespace App\Services\Whatsapp;

use App\DataTransferObjects\SentMessage;
use App\Domain\Notifications\ImportantAlerts;
use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp through WSLA's official API (`/api/oficial/*`).
 *
 * Only what WSLA's own documentation and Postman collection confirm is used:
 * the endpoints, the Bearer token, the request fields, and the delivery fields
 * `message-status` returns. Everything the documentation leaves open — the full
 * body of a reply, WSLA's own error codes, the shape of a webhook delivery, the
 * answer of `validate-template`, `check-window` and `media-limits` — is read
 * defensively here and settled by the live test in docs/WSLA.md, never guessed
 * into a rule: an answer that does not say yes or no in a field we recognise is
 * "unproven", and unproven never opens a gate.
 *
 * One token per workspace, bound to one number, read off that workspace's own
 * integration row. Nothing is shared between tenants and nothing is called from
 * a browser.
 */
class WslaWhatsappProvider implements SendsMedia, WhatsappProviderInterface
{
    public function key(): string
    {
        return 'wsla';
    }

    public function sendText(Integration $integration, string $toPhone, string $body): SentMessage
    {
        $number = $this->number($toPhone);

        if ($number === null) {
            return $this->invalidNumber();
        }

        return $this->post($integration, 'send/text', [
            'number' => $number,
            'body' => $body,
            'previewUrl' => false,
        ]);
    }

    public function sendTemplate(
        Integration $integration,
        string $toPhone,
        string $templateName,
        string $language,
        array $parameters = [],
    ): SentMessage {
        $number = $this->number($toPhone);

        if ($number === null) {
            return $this->invalidNumber();
        }

        $payload = [
            'number' => $number,
            'templateName' => $templateName,
            'language' => $language,
        ];

        // Omitted when empty: a body component against a template that has no
        // variables is a mismatch, the same as on Meta's own API.
        if ($parameters !== []) {
            $payload['components'] = [[
                'type' => 'body',
                'parameters' => array_map(
                    fn (string $value) => ['type' => 'text', 'text' => $value],
                    array_values($parameters),
                ),
            ]];
        }

        return $this->post($integration, 'send/template', $payload);
    }

    /**
     * By multipart file (field `media`, one of the three documented ways), so a
     * brochure is never exposed through a public link that something other than
     * the customer could open.
     *
     * The caption field name is not in WSLA's documentation. It is sent, and the
     * live test says whether WSLA keeps it; if not, the file still arrives.
     */
    public function sendDocument(
        Integration $integration,
        string $toPhone,
        string $contents,
        string $mime,
        string $filename,
        ?string $caption = null,
    ): SentMessage {
        return $this->upload($integration, 'send/document', $toPhone, $contents, $mime, $filename, $caption);
    }

    /**
     * An image, a video, an audio file or a document, at `send/{kind}` with the same multipart `media` field.
     *
     * The type and size are checked against WhatsApp's own limits first, so a file that cannot arrive is refused with a
     * sentence a person can act on and never uploaded. An audio message carries no caption on WhatsApp, so none is
     * sent. The endpoints are the ones WSLA lists; whether each one keeps the caption is part of the live test.
     */
    public function sendMedia(
        Integration $integration,
        string $toPhone,
        string $kind,
        string $contents,
        string $mime,
        string $filename,
        ?string $caption = null,
    ): SentMessage {
        $check = MediaLimits::check($kind, $mime, strlen($contents));

        if (! $check['ok']) {
            return SentMessage::failed($check['code'], $check['reason']);
        }

        return $this->upload(
            $integration,
            'send/'.$kind,
            $toPhone,
            $contents,
            $mime,
            $filename,
            $kind === MediaLimits::AUDIO ? null : $caption,
        );
    }

    /**
     * WSLA does not sign what it sends, so there is nothing to verify here and
     * the answer is always "reject". The WSLA webhook proves itself with the
     * secret in its own URL instead — see WslaWebhookController.
     */
    public function verifySignature(Integration $integration, string $rawBody, ?string $signature): bool
    {
        return false;
    }

    /**
     * Whether the message really arrived. Fields are the documented ones:
     * hasStatus, deliveryStatus (accepted|sent|delivered|read|failed),
     * errorCode, failureReason, failureHelpUrl.
     *
     * @return array{ok:bool,has_status:bool,status:?string,error_code:?string,reason:?string,help_url:?string,error?:string}
     */
    public function messageStatus(Integration $integration, string $wamid): array
    {
        $token = $this->token($integration);

        if ($token === null) {
            return $this->statusError('not_configured');
        }

        try {
            $response = $this->http($token)->get($this->url('message-status'), ['wamid' => $wamid]);
        } catch (\Throwable $e) {
            $this->logTransport($integration, $e);

            return $this->statusError('transport_error');
        }

        if ($response->status() === 401 || $response->status() === 403) {
            $this->markRejected($integration);

            return $this->statusError((string) $response->status());
        }

        if ($response->failed()) {
            return $this->statusError((string) $response->status());
        }

        $json = $response->json() ?? [];
        $json = is_array($json['data'] ?? null) ? $json['data'] : $json;

        return [
            'ok' => true,
            'has_status' => (bool) ($json['hasStatus'] ?? false),
            'status' => isset($json['deliveryStatus']) ? (string) $json['deliveryStatus'] : null,
            'error_code' => isset($json['errorCode']) ? (string) $json['errorCode'] : null,
            'reason' => isset($json['failureReason']) ? (string) $json['failureReason'] : null,
            'help_url' => isset($json['failureHelpUrl']) ? (string) $json['failureHelpUrl'] : null,
        ];
    }

    /**
     * The workspace's approved templates, for choosing the welcome message.
     * Doubles as the connection test: the cheapest authenticated call WSLA
     * documents, and it messages no customer.
     *
     * The shape of the reply is not documented, so this reads a list from the
     * root or from `templates` / `data` and keeps only a name, a language and,
     * when sent, a status.
     *
     * @return array{ok:bool,detail:string,templates:array<int,array{name:string,language:?string,status:?string}>}
     */
    public function templates(Integration $integration): array
    {
        $token = $this->token($integration);

        if ($token === null) {
            return ['ok' => false, 'detail' => 'Add the WSLA connection token first.', 'templates' => []];
        }

        try {
            $response = $this->http($token)->get($this->url('templates'));
        } catch (\Throwable $e) {
            $this->logTransport($integration, $e);

            return ['ok' => false, 'detail' => 'Could not reach WSLA.', 'templates' => []];
        }

        if ($response->status() === 401 || $response->status() === 403) {
            $this->markRejected($integration);

            return ['ok' => false, 'detail' => 'WSLA rejected this token.', 'templates' => []];
        }

        if ($response->failed()) {
            return ['ok' => false, 'detail' => 'WSLA answered '.$response->status().'.', 'templates' => []];
        }

        $json = $response->json() ?? [];
        $list = array_is_list($json) ? $json : ($json['templates'] ?? $json['data'] ?? []);
        $found = [];

        foreach (is_array($list) ? $list : [] as $item) {
            if (is_array($item) && filled($item['name'] ?? null)) {
                $found[] = [
                    'name' => (string) $item['name'],
                    'language' => isset($item['language']) && is_string($item['language']) ? $item['language'] : null,
                    // Read when WSLA sends it. Absent means "not said", which is never taken as approved.
                    'status' => isset($item['status']) && is_string($item['status']) ? strtolower($item['status']) : null,
                ];
            }
        }

        return ['ok' => true, 'detail' => 'Connected.', 'templates' => $found];
    }

    /**
     * Asks WSLA whether this template name and language can be sent, before a person marks it approved for a project.
     *
     * The shape of the answer is not documented. A yes or no is read only from a boolean WSLA sends under a name that
     * means it (`valid`, `isValid`, `approved`, `exists`); anything else is "unproven", which never counts as a yes. A
     * 4xx that is not an auth or rate refusal is read as "no" with WSLA's own words, the safe direction.
     *
     * @return array{ok:bool,valid:?bool,proven:bool,detail:string}
     */
    public function validateTemplate(Integration $integration, string $templateName, string $language): array
    {
        $token = $this->token($integration);

        if ($token === null) {
            return ['ok' => false, 'valid' => null, 'proven' => false, 'detail' => 'Add the WSLA connection token first.'];
        }

        try {
            $response = $this->http($token)->asJson()->post($this->url('validate-template'), [
                'templateName' => $templateName,
                'language' => $language,
            ]);
        } catch (\Throwable $e) {
            $this->logTransport($integration, $e);

            return ['ok' => false, 'valid' => null, 'proven' => false, 'detail' => 'Could not reach WSLA.'];
        }

        if (in_array($response->status(), [401, 403], true)) {
            $this->markRejected($integration);

            return ['ok' => false, 'valid' => null, 'proven' => false, 'detail' => 'WSLA rejected this token.'];
        }

        if ($response->status() === 429 || $response->serverError()) {
            return ['ok' => false, 'valid' => null, 'proven' => false, 'detail' => 'WSLA answered '.$response->status().'. Try again.'];
        }

        $json = $response->json() ?? [];
        $json = is_array($json) ? $json : [];

        if ($response->failed()) {
            return ['ok' => true, 'valid' => false, 'proven' => true, 'detail' => $this->reasonFrom($json) ?? 'WSLA does not accept this template name and language.'];
        }

        $flag = $this->booleanFrom($json, ['valid', 'isValid', 'approved', 'exists']);

        return [
            'ok' => true,
            'valid' => $flag,
            'proven' => $flag !== null,
            'detail' => $flag === null
                ? 'WSLA answered, but not with a yes or a no we can read.'
                : ($flag ? 'Valid.' : ($this->reasonFrom($json) ?? 'WSLA does not accept this template.')),
        ];
    }

    /**
     * Whether free text may go to this number now, according to WSLA.
     *
     * The field names are not documented, so `open` is a boolean only when WSLA sends one under a name that says it;
     * otherwise it is null and the caller treats the window as not proven.
     *
     * @return array{ok:bool,open:?bool,proven:bool}
     */
    public function checkWindow(Integration $integration, string $toPhone): array
    {
        $none = ['ok' => false, 'open' => null, 'proven' => false];
        $token = $this->token($integration);
        $number = $this->number($toPhone);

        if ($token === null || $number === null) {
            return $none;
        }

        try {
            $response = $this->http($token)->get($this->url('check-window/'.$number));
        } catch (\Throwable $e) {
            $this->logTransport($integration, $e);

            return $none;
        }

        if (in_array($response->status(), [401, 403], true)) {
            $this->markRejected($integration);

            return $none;
        }

        if ($response->failed()) {
            return $none;
        }

        $json = $response->json() ?? [];
        $open = $this->booleanFrom(is_array($json) ? $json : [], ['open', 'windowOpen', 'isOpen', 'inWindow', 'withinWindow', 'canSendFreeText']);

        return ['ok' => true, 'open' => $open, 'proven' => $open !== null];
    }

    /**
     * WSLA's own media limits, as it states them. Shown to the admin; the checks that refuse a file are the local
     * `MediaLimits`, because the reply's field names are not documented.
     *
     * @return array{ok:bool,limits:array<string,scalar|null>}
     */
    public function mediaLimits(Integration $integration): array
    {
        $token = $this->token($integration);

        if ($token === null) {
            return ['ok' => false, 'limits' => []];
        }

        try {
            $response = $this->http($token)->get($this->url('media-limits'));
        } catch (\Throwable $e) {
            $this->logTransport($integration, $e);

            return ['ok' => false, 'limits' => []];
        }

        if (in_array($response->status(), [401, 403], true)) {
            $this->markRejected($integration);
        }

        if ($response->failed()) {
            return ['ok' => false, 'limits' => []];
        }

        $flat = [];
        $walk = function ($value, string $prefix) use (&$flat, &$walk) {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $walk($v, $prefix === '' ? (string) $k : $prefix.'.'.$k);
                }
            } elseif (is_scalar($value) || $value === null) {
                $flat[mb_substr($prefix, 0, 80)] = is_string($value) ? mb_substr($value, 0, 120) : $value;
            }
        };
        $walk($response->json() ?? [], '');

        return ['ok' => true, 'limits' => array_slice($flat, 0, 40, true)];
    }

    // ------------------------------------------------------------------

    /** @param array<string,mixed> $payload */
    private function post(Integration $integration, string $path, array $payload): SentMessage
    {
        $token = $this->token($integration);

        if ($token === null) {
            return SentMessage::failed('not_configured', 'WSLA is not configured for this workspace.');
        }

        try {
            $response = $this->http($token)->asJson()->post($this->url($path), $payload);
        } catch (\Throwable $e) {
            return $this->sendTransportFailure($integration, $e);
        }

        return $this->readSend($integration, $response);
    }

    private function upload(
        Integration $integration,
        string $path,
        string $toPhone,
        string $contents,
        string $mime,
        string $filename,
        ?string $caption,
    ): SentMessage {
        $token = $this->token($integration);

        if ($token === null) {
            return SentMessage::failed('not_configured', 'WSLA is not configured for this workspace.');
        }

        $number = $this->number($toPhone);

        if ($number === null) {
            return $this->invalidNumber();
        }

        $fields = array_filter([
            'number' => $number,
            'caption' => $caption,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->http($token)
                ->attach('media', $contents, $filename, ['Content-Type' => $mime])
                ->post($this->url($path), $fields);
        } catch (\Throwable $e) {
            return $this->sendTransportFailure($integration, $e);
        }

        return $this->readSend($integration, $response);
    }

    /**
     * 200 plus a messageId means WSLA handed it to Meta — not that it arrived.
     * Arrival is `messageStatus`, which the follow-up job asks.
     *
     * Not every failure says the same thing about the message. A 4xx is a refusal: it was not sent. A 429 is "not now".
     * A 500, 502 or 503 is an error WSLA reported. But a 504, or a 200 with no id, leaves the message possibly sent —
     * those are `unknown_outcome`, never retried and never moved to another channel.
     */
    private function readSend(Integration $integration, Response $response): SentMessage
    {
        $json = $response->json() ?? [];
        $json = is_array($json) ? $json : [];

        if ($response->status() === 401 || $response->status() === 403) {
            $this->markRejected($integration);

            return SentMessage::failed((string) $response->status(), 'WSLA rejected this workspace\'s token.', $this->redact($json));
        }

        if ($response->status() === 504) {
            return SentMessage::failed(SendFailure::UNKNOWN_OUTCOME, 'WSLA\'s gateway timed out; the message may or may not have been sent.', $this->redact($json));
        }

        if ($response->failed()) {
            $payload = $this->redact($json);

            if ($response->status() === 429) {
                // Capped, so a provider asking for an hour cannot park a message for an hour.
                $payload['retry_after'] = max(0, min((int) $response->header('Retry-After'), 900));
            }

            return SentMessage::failed(
                (string) $response->status(),
                $this->reasonFrom($json) ?? 'WSLA rejected this message.',
                $payload,
            );
        }

        $id = $json['messageId'] ?? ($json['data']['messageId'] ?? null);

        // Accepted with nothing to follow it by: it probably left, so it is neither called failed nor sent twice.
        return filled($id)
            ? SentMessage::accepted((string) $id, $this->redact($json))
            : SentMessage::failed(SendFailure::UNKNOWN_OUTCOME, 'WSLA accepted the request without returning a message id.', $this->redact($json));
    }

    /**
     * The send call itself threw. If the connection was never made (no DNS, refused, TLS refused) nothing was sent and
     * the attempt may be repeated. Anything else — a timeout, a reset mid-request — leaves it unknown.
     */
    private function sendTransportFailure(Integration $integration, \Throwable $e): SentMessage
    {
        $this->logTransport($integration, $e);

        if ($e instanceof ConnectionException && preg_match('/cURL error (6|7|35|60):/', $e->getMessage())) {
            return SentMessage::failed('transport_error', 'Could not reach WSLA. Try again.');
        }

        return SentMessage::failed(SendFailure::UNKNOWN_OUTCOME, 'The connection to WSLA was cut after the message was sent; it may or may not have arrived.');
    }

    private function logTransport(Integration $integration, \Throwable $e): void
    {
        // The exception text can repeat the message body, which is the
        // customer's data; the class says enough.
        Log::warning('wsla.transport_failed', [
            'integration' => $integration->uuid,
            'exception' => $e::class,
        ]);
    }

    /**
     * A refused token will not heal by retrying. The integration says so, so the
     * workspace's admin sees it on the integrations screen instead of finding
     * out from a lead who was never welcomed.
     */
    private function markRejected(Integration $integration): void
    {
        $integration->forceFill([
            'status' => Integration::ERROR,
            'last_error' => 'WSLA rejected the connection token. Paste a fresh one from WSLA.',
        ])->saveQuietly();

        // Once a day per connection, to the workspace's admins: nothing goes through it until it is fixed.
        ImportantAlerts::integrationFailure((int) $integration->tenant_id, 'provider_disconnected', 'wsla:'.$integration->id, ['provider_name' => 'WSLA']);
    }

    private function token(Integration $integration): ?string
    {
        $token = ($integration->credentials ?? [])['wsla_token'] ?? null;

        return filled($token) ? (string) $token : null;
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->timeout((int) config('services.wsla.timeout'))
            ->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.wsla.base_url'), '/').'/api/oficial/'.$path;
    }

    /**
     * International digits, no plus and no spaces: 9665XXXXXXXX. Through the shared normaliser, so a local number is
     * made international and one that cannot be a WhatsApp number is refused (null) instead of being sent as digits.
     */
    private function number(string $phone): ?string
    {
        return app(WhatsappNumber::class)->forProvider($phone);
    }

    private function invalidNumber(): SentMessage
    {
        return SentMessage::failed('invalid_number', 'This is not a WhatsApp number we can send to.');
    }

    /**
     * The first of these keys that holds a real boolean, at the root or under `data`; otherwise null.
     *
     * @param  array<string,mixed>  $json
     * @param  list<string>  $keys
     */
    private function booleanFrom(array $json, array $keys): ?bool
    {
        $scopes = [$json, is_array($json['data'] ?? null) ? $json['data'] : []];

        foreach ($scopes as $scope) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $scope) && is_bool($scope[$key])) {
                    return $scope[$key];
                }
            }
        }

        return null;
    }

    private function reasonFrom(array $json): ?string
    {
        foreach (['message', 'error', 'detail'] as $key) {
            if (is_string($json[$key] ?? null) && $json[$key] !== '') {
                return mb_substr($json[$key], 0, 300);
            }
        }

        return null;
    }

    /** @return array{ok:bool,has_status:bool,status:?string,error_code:?string,reason:?string,help_url:?string,error:string} */
    private function statusError(string $code): array
    {
        return [
            'ok' => false, 'has_status' => false, 'status' => null,
            'error_code' => null, 'reason' => null, 'help_url' => null, 'error' => $code,
        ];
    }

    private function redact(array $payload): array
    {
        array_walk_recursive($payload, function (&$value, $key) {
            if (is_string($key) && preg_match('/token|secret|authorization|signature/i', $key)) {
                $value = '[redacted]';
            }
        });

        return $payload;
    }
}
