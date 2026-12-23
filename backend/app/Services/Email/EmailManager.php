<?php

namespace App\Services\Email;

use App\Domain\Mail\Mailbox\GmailMailer;
use App\Domain\Mail\Mailbox\Mailbox;
use App\Domain\Mail\Mailbox\OutlookMailer;
use App\Domain\Mail\MailerProvider;
use App\Domain\Mail\MailerRegistry;
use App\Domain\Mail\Providers\TenantSmtpMailer;
use App\Enums\IntegrationProvider;
use App\Models\Integration;

/**
 * Which door an email to a lead leaves by.
 *
 * Four answers, and the difference between them is the whole honesty of the
 * channel:
 *
 *   gmail,    the workspace connected its own Gmail or Outlook account by OAuth: the message leaves from that
 *   outlook   address through the provider's API, and the customer's reply comes back to the same mailbox
 *   smtp      the workspace gave us its own mail server, so the message leaves
 *             from its own domain and its own reputation
 *   platform  the product's own provider (App\Domain\Mail), configured and able
 *             to send. The customer's mail provider sees us rather than them
 *   mock      the product's provider only writes it down (the log), or has no
 *             keys: the pipeline runs, nothing is sent. Reported as such
 *             everywhere, because an email that was written to a log file and
 *             called "sent" is a lead who never heard back.
 *
 * Both doors are a MailerProvider; nothing here, or anywhere, reaches for
 * Laravel's default mailer.
 */
class EmailManager
{
    /** Stored encrypted; the password is never read back. */
    public const SECRETS = ['password'];

    public const CONFIG = ['host', 'port', 'username', 'encryption', 'from_address', 'from_name'];

    public function __construct(private MailerRegistry $registry) {}

    public function integration(): ?Integration
    {
        return Integration::where('provider', IntegrationProvider::Email->value)->first();
    }

    /** Whether the workspace has given us a complete mail server. */
    public function isLive(?Integration $integration): bool
    {
        if (! $integration) {
            return false;
        }

        return filled($integration->config['host'] ?? null)
            && filled($integration->config['from_address'] ?? null)
            && filled($integration->config['username'] ?? null)
            && filled($integration->credentials['password'] ?? null);
    }

    /**
     * The workspace's connected Gmail or Outlook account, when it has one that can send.
     *
     * A connection that must be authorised again is passed over, not used: the message then leaves by the next door
     * and the screen says the mailbox needs reconnecting, rather than the email failing for good.
     */
    public function mailbox(): ?Integration
    {
        return Integration::whereIn('provider', [IntegrationProvider::Gmail->value, IntegrationProvider::Outlook->value])
            ->where('is_active', true)
            ->where('status', Integration::CONNECTED)
            ->get()
            ->first(fn (Integration $i) => filled($i->credentials['refresh_token'] ?? null) && filled($i->config['address'] ?? null));
    }

    /** Whether mail leaves from an address the workspace owns (its mailbox or its own server), not the platform's. */
    public function ownsSender(): bool
    {
        return in_array($this->provider(), ['smtp', 'gmail', 'outlook'], true);
    }

    /** @return 'gmail'|'outlook'|'smtp'|'platform'|'mock' */
    public function provider(?Integration $integration = null): string
    {
        if ($mailbox = $this->mailbox()) {
            return Mailbox::providerOf($mailbox);
        }

        $integration ??= $this->integration();

        if ($this->isLive($integration)) {
            return 'smtp';
        }

        $door = $this->registry->current();

        return $door->delivers() && $door->isConfigured() ? 'platform' : 'mock';
    }

    public function canSend(?Integration $integration = null): bool
    {
        // The mock "sends" too, which is why `mode` exists: the button works,
        // and the screen says what working means.
        return true;
    }

    /** The door itself: the workspace's own server when it gave one, else the product's provider. */
    public function door(?Integration $integration = null): MailerProvider
    {
        if ($mailbox = $this->mailbox()) {
            return Mailbox::providerOf($mailbox) === Mailbox::OUTLOOK ? new OutlookMailer($mailbox) : new GmailMailer($mailbox);
        }

        $integration ??= $this->integration();

        return $this->isLive($integration) ? new TenantSmtpMailer($integration) : $this->registry->current();
    }

    /**
     * The visible sender.
     *
     * The workspace's own address when it gave one. Otherwise the platform's,
     * under the company's name — and the lead's reply goes to the rep's
     * workspace, not to a no-reply box that nobody reads.
     *
     * @return array{address:string,name:string}
     */
    public function from(?Integration $integration, ?string $company): array
    {
        if ($mailbox = $this->mailbox()) {
            return ['address' => (string) $mailbox->config['address'], 'name' => $company ?: (string) ($mailbox->config['name'] ?? '')];
        }

        if ($this->isLive($integration)) {
            return [
                'address' => $integration->config['from_address'],
                'name' => ($integration->config['from_name'] ?? null) ?: (string) $company,
            ];
        }

        return [
            'address' => (string) config('leadflow_mail.from.address'),
            'name' => $company ?: (string) config('leadflow_mail.from.name'),
        ];
    }
}
