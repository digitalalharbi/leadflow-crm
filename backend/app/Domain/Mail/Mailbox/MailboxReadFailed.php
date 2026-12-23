<?php

namespace App\Domain\Mail\Mailbox;

/** The provider refused or could not be read; the reason is a code, never the provider's reply. */
final class MailboxReadFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
