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
use App\Models\User;
use Illuminate\Support\Collection;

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
     * Every mailbox of this workspace that can send right now, the workspace's shared one first.
     *
     * A connection that must be authorised again is passed over, not used: the message then leaves by the next door
     * and the screen says the mailbox needs reconnecting, rather than the email failing for good.
     *
     * @return Collection<int,Integration>
     */
    public function mailboxes(): Collection
    {
        return Integration::whereIn('provider', [IntegrationProvider::Gmail->value, IntegrationProvider::Outlook->value])
            ->orderBy('id')
            ->get()
            ->filter(fn (Integration $i) => Mailbox::usable($i))
            ->sortBy(fn (Integration $i) => Mailbox::isPersonal($i) ? 1 : 0)
            ->values();
    }

    /**
     * The workspace's shared Gmail or Outlook account, when it has one that can send. Nothing automatic ever sends
     * from a person's own mailbox.
     */
    public function mailbox(): ?Integration
    {
        return $this->mailboxes()->first(fn (Integration $i) => ! Mailbox::isPersonal($i));
    }

    /**
     * The mailbox a message leaves from.
     *
     * The one that was chosen, if it is still usable and the sender may use it (the workspace's shared one, or their
     * own); otherwise the sender's own mailbox; otherwise the workspace's shared one; otherwise none — and the message
     * leaves by the next door (own server, platform) exactly as before.
     */
    public function mailboxFor(?User $sender, ?int $chosenId = null): ?Integration
    {
        $mine = $this->mailboxes()->filter(fn (Integration $i) => ! Mailbox::isPersonal($i) || ($sender !== null && Mailbox::ownerId($i) === (int) $sender->id));

        if ($chosenId !== null && ($chosen = $mine->firstWhere('id', $chosenId))) {
            return $chosen;
        }

        return $mine->first(fn (Integration $i) => $sender !== null && Mailbox::ownerId($i) === (int) $sender->id)
            ?? $mine->first(fn (Integration $i) => ! Mailbox::isPersonal($i));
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
    public function door(?Integration $integration = null, ?Integration $mailbox = null): MailerProvider
    {
        if ($mailbox ??= $this->mailbox()) {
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
    public function from(?Integration $integration, ?string $company, ?Integration $mailbox = null): array
    {
        if ($mailbox ??= $this->mailbox()) {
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
