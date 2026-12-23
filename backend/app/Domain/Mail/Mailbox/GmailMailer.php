<?php

namespace App\Domain\Mail\Mailbox;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Sends through the Gmail API (`users.messages.send`) as the connected account. */
final class GmailMailer extends MailboxMailer
{
    protected function provider(): string
    {
        return Mailbox::GMAIL;
    }

    protected function transmit(string $mime, string $token, string $messageId): Response
    {
        return Http::withToken($token)->acceptJson()->timeout(20)
            ->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', ['raw' => rtrim(strtr(base64_encode($mime), '+/', '-_'), '=')]);
    }

    /** Gmail can rewrite the Message-ID; the one it kept is what a customer's reply will point to, so it is read back. */
    protected function stampedId(Response $response, string $token): ?string
    {
        $id = $response->json('id');

        if (! is_string($id) || $id === '') {
            return null;
        }

        $meta = Http::withToken($token)->acceptJson()->timeout(10)
            ->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$id}", ['format' => 'metadata', 'metadataHeaders' => 'Message-ID']);

        foreach ((array) $meta->json('payload.headers', []) as $header) {
            if (strtolower((string) ($header['name'] ?? '')) === 'message-id' && filled($header['value'] ?? null)) {
                return trim((string) $header['value'], '<> ');
            }
        }

        return null;
    }
}
