<?php

namespace App\Domain\Mail\Mailbox;

use App\Domain\Mail\DeliveryResult;
use App\Domain\Mail\MailerProvider;
use App\Domain\Mail\OutboundEmail;
use App\Models\Integration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * An email that leaves through the workspace's own Gmail or Outlook account, over the provider's API.
 *
 * It is a MailerProvider like every other door, so the queue, the retries, the delivery log and the screens know
 * nothing of it. The message is built as ordinary MIME (the same headers the SMTP door writes: threading, list
 * unsubscribe, reply-to) and handed to the provider as it is.
 *
 * The visible sender is whatever the provider says the account is: both Gmail and Graph refuse or rewrite any other
 * From, so the one stored at connection time is used, with the workspace's display name.
 */
abstract class MailboxMailer implements MailerProvider
{
    public function __construct(protected Integration $integration, protected ?MailboxTokens $tokens = null)
    {
        $this->tokens ??= app(MailboxTokens::class);
    }

    abstract protected function provider(): string;

    /** Hands the finished MIME to the provider. */
    abstract protected function transmit(string $mime, string $token, string $messageId): Response;

    /** The Message-ID the provider actually stamped, when it differs from the one we chose; null keeps ours. */
    protected function stampedId(Response $response, string $token): ?string
    {
        return null;
    }

    public function key(): string
    {
        return $this->provider();
    }

    public function delivers(): bool
    {
        return true;
    }

    public function isConfigured(): bool
    {
        return $this->requires() === [];
    }

    public function requires(): array
    {
        return array_values(array_filter([
            ! app(MailboxOAuth::class)->configured($this->provider()) ? 'platform_app' : null,
            blank($this->integration->credentials['refresh_token'] ?? null) ? 'connection' : null,
            blank($this->integration->config['address'] ?? null) ? 'address' : null,
        ]));
    }

    public function send(OutboundEmail $email): DeliveryResult
    {
        if (! $this->isConfigured()) {
            return DeliveryResult::failed('The workspace mailbox is not connected: '.implode(', ', $this->requires()).' missing.', retryable: false);
        }

        if (Mailbox::needsReconnect($this->integration)) {
            return DeliveryResult::failed('The mailbox must be connected again ('.$this->integration->last_error.').', retryable: false);
        }

        try {
            $messageId = trim((string) ($email->headers['Message-ID'] ?? ''), '<> ')
                ?: Str::uuid().'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'mohtam.local');
            $mime = $this->mime($email, $messageId);

            $response = $this->withToken(fn (string $token) => $this->transmit($mime, $token, $messageId));

            if ($response === null) {
                return DeliveryResult::failed('The mailbox could not be used: '.($this->integration->last_error ?: 'token_unavailable'), retryable: ! Mailbox::needsReconnect($this->integration));
            }

            if ($response->successful()) {
                $stamped = null;

                try {
                    $stamped = $this->stampedId($response, (string) $this->integration->credentials['access_token']);
                } catch (Throwable) {
                    // The email is sent; failing to read its id back must not report it as a failure.
                }

                return DeliveryResult::sent($stamped ?: $messageId);
            }

            return $this->refusal($response);
        } catch (Throwable $e) {
            // A timeout may have come after the provider accepted it; trying again is the lesser harm than losing it.
            return DeliveryResult::failed(Str::limit($e->getMessage(), 300, ''), retryable: true);
        }
    }

    /** @param  callable(string):Response  $do */
    protected function withToken(callable $do): ?Response
    {
        return $this->tokens->call($this->integration, $do);
    }

    protected function refusal(Response $response): DeliveryResult
    {
        $status = $response->status();
        $reason = (string) ($response->json('error.message') ?: $response->json('error.errors.0.message') ?: $response->json('error_description') ?: 'HTTP '.$status);
        $quota = str_contains(strtolower($response->body()), 'ratelimit') || str_contains(strtolower($response->body()), 'quota');

        // 429 and 5xx pass by themselves; a 403 for quota too. A malformed address, a missing scope or a revoked
        // grant do not, and trying again only repeats them.
        $retryable = $status === 429 || $status >= 500 || ($status === 403 && $quota) || $status === 408;

        return DeliveryResult::failed("{$this->provider()} refused ({$status}): ".Str::limit($reason, 300, ''), retryable: $retryable);
    }

    /** Ordinary MIME with the threading and list headers the other doors write. */
    protected function mime(OutboundEmail $email, string $messageId): string
    {
        $address = (string) $this->integration->config['address'];
        $name = $email->fromName !== '' ? $email->fromName : (string) ($this->integration->config['name'] ?? '');

        $message = (new Email)
            ->from(new Address($address, $name))
            ->to(new Address($email->toEmail, (string) $email->toName))
            ->subject($email->subject)
            ->html($email->html);

        if ($email->text !== null) {
            $message->text($email->text);
        }

        if (filled($email->replyTo)) {
            $message->replyTo($email->replyTo);
        }

        $headers = $message->getHeaders();
        $named = [];

        foreach ($email->headers as $headerName => $value) {
            if (blank($value)) {
                continue;
            }

            $named[strtolower($headerName)] = true;
            in_array(strtolower($headerName), OutboundEmail::ID_HEADERS, true)
                ? $headers->addIdHeader($headerName, trim((string) $value, '<> '))
                : $headers->addTextHeader($headerName, (string) $value);
        }

        if (! isset($named['message-id'])) {
            $headers->addIdHeader('Message-ID', $messageId);
        }

        return $message->toString();
    }
}
