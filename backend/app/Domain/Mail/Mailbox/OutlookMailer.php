<?php

namespace App\Domain\Mail\Mailbox;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Sends through Microsoft Graph (`/me/sendMail`) as the connected account.
 *
 * The message goes as MIME (base64, `text/plain`), the form Graph offers for keeping every header; the JSON form
 * accepts only custom `x-` headers, which would lose the threading and unsubscribe headers. Graph answers 202 with no
 * id, so the Message-ID is the one we wrote.
 */
final class OutlookMailer extends MailboxMailer
{
    protected function provider(): string
    {
        return Mailbox::OUTLOOK;
    }

    protected function transmit(string $mime, string $token, string $messageId): Response
    {
        return Http::withToken($token)->timeout(20)->withBody(base64_encode($mime), 'text/plain')
            ->post('https://graph.microsoft.com/v1.0/me/sendMail');
    }
}
