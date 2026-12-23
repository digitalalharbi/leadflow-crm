<?php

namespace App\Domain\Mail;

use App\Services\Email\EmailManager;
use Throwable;

/**
 * Whether the domain this workspace's mail leaves from publishes SPF, DKIM and DMARC, read from live DNS on the server.
 *
 * States, never a guess:
 *   ok            all three records are there
 *   partial       at least one is missing or wrong (each record carries its own status)
 *   unchecked     the sending domain is not ours to publish records for (a shared mailbox domain such as gmail.com),
 *                 or there is no real sender yet (the demo provider writes mail down and sends nothing)
 *   unreachable   the resolver gave no answer to any question, so absence cannot be told from failure
 */
class SenderDomainCheck
{
    /** Domains a person's mailbox lives on but a company does not control. Their authentication is the provider's. */
    private const SHARED = ['gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'office365.com', 'yahoo.com', 'icloud.com'];

    public function __construct(private readonly EmailManager $mail) {}

    /** @return array<string,mixed> */
    public function check(?string $companyName = null): array
    {
        $provider = $this->mail->provider();
        $from = $this->mail->from($this->mail->integration(), $companyName, $this->mail->mailbox());
        $address = (string) $from['address'];
        $domain = str_contains($address, '@') ? strtolower(substr($address, strrpos($address, '@') + 1)) : null;

        $base = ['provider' => $provider, 'address' => $address ?: null, 'domain' => $domain];

        if ($provider === 'mock' || $domain === null || $domain === '') {
            return $base + ['state' => 'unchecked', 'reason' => 'no_sender', 'records' => null];
        }

        if (in_array($domain, self::SHARED, true)) {
            return $base + ['state' => 'unchecked', 'reason' => 'shared_domain', 'records' => null];
        }

        $answered = false;
        $lookup = app(DnsLookup::class);

        try {
            $result = (new EmailDnsReadiness(function (string $host, int $type) use ($lookup, &$answered) {
                $records = $lookup($host, $type);
                $answered = $answered || $records !== [];

                return $records;
            }))->check($domain);
        } catch (Throwable) {
            return $base + ['state' => 'unreachable', 'reason' => 'resolver', 'records' => null];
        }

        if (! $answered) {
            return $base + ['state' => 'unreachable', 'reason' => 'resolver', 'records' => null];
        }

        $records = [];

        foreach (['spf', 'dkim', 'dmarc'] as $key) {
            // The sentences the readiness check writes are English operator notes; the screen needs only the verdict.
            $records[$key] = $result[$key]['status'];
        }

        return $base + ['state' => $result['ready'] ? 'ok' : 'partial', 'reason' => null, 'records' => $records, 'mx' => $result['mx']['status']];
    }
}
