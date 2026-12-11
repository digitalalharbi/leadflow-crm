<?php

namespace App\Services\Whatsapp;

use App\DataTransferObjects\SentMessage;
use App\Models\Integration;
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
 * body of a reply, WSLA's own error codes, the shape of a webhook delivery — is
 * read defensively here and settled by the live test in docs/WSLA.md, never
 * guessed into a rule.
 *
 * One token per workspace, bound to one number, read off that workspace's own
 * integration row. Nothing is shared between tenants and nothing is called from
 * a browser.
 */
class WslaWhatsappProvider implements WhatsappProviderInterface
{
    public function key(): string
    {
        return 'wsla';
    }

    public function sendText(Integration $integration, string $toPhone, string $body): SentMessage
    {
        return $this->post($integration, 'send/text', [
            'number' => $this->number($toPhone),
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
        $payload = [
            'number' => $this->number($toPhone),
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
        $token = $this->token($integration);

        if ($token === null) {
            return SentMessage::failed('not_configured', 'WSLA is not configured for this workspace.');
        }

        $fields = array_filter([
            'number' => $this->number($toPhone),
            'caption' => $caption,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->http($token)
                ->attach('media', $contents, $filename, ['Content-Type' => $mime])
                ->post($this->url('send/document'), $fields);
        } catch (\Throwable $e) {
            return $this->transportFailure($integration, $e);
        }

        return $this->readSend($integration, $response);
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
            $this->transportFailure($integration, $e);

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
     * root or from `templates` / `data` and keeps only a name and a language.
     *
     * @return array{ok:bool,detail:string,templates:array<int,array{name:string,language:?string}>}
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
            $this->transportFailure($integration, $e);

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
                ];
            }
        }

        return ['ok' => true, 'detail' => 'Connected.', 'templates' => $found];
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
            return $this->transportFailure($integration, $e);
        }

        return $this->readSend($integration, $response);
    }

    /**
     * 200 plus a messageId means WSLA handed it to Meta — not that it arrived.
     * Arrival is `messageStatus`, which the follow-up job asks.
     */
    private function readSend(Integration $integration, Response $response): SentMessage
    {
        $json = $response->json() ?? [];

        if ($response->status() === 401 || $response->status() === 403) {
            $this->markRejected($integration);

            return SentMessage::failed((string) $response->status(), 'WSLA rejected this workspace\'s token.', $this->redact($json));
        }

        if ($response->failed()) {
            return SentMessage::failed(
                (string) $response->status(),
                $this->reasonFrom($json) ?? 'WSLA rejected this message.',
                $this->redact($json),
            );
        }

        $id = $json['messageId'] ?? ($json['data']['messageId'] ?? null);

        return filled($id)
            ? SentMessage::accepted((string) $id, $this->redact($json))
            : SentMessage::failed('no_message_id', 'WSLA accepted the request without returning a message id.', $this->redact($json));
    }

    private function transportFailure(Integration $integration, \Throwable $e): SentMessage
    {
        // The exception text can repeat the message body, which is the
        // customer's data; the class says enough.
        Log::warning('wsla.transport_failed', [
            'integration' => $integration->uuid,
            'exception' => $e::class,
        ]);

        return SentMessage::failed('transport_error', 'Could not reach WSLA. Try again.');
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

    /** International digits only, no plus and no spaces: 9665XXXXXXXX. */
    private function number(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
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
