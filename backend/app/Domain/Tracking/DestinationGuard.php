<?php

namespace App\Domain\Tracking;

use App\Models\TrackingApprovedHost;
use App\Models\TrackingLink;
use App\Services\Leads\PhoneNormalizer;
use Illuminate\Validation\ValidationException;

/**
 * Where a link may send people — and nowhere else.
 *
 * A link is a promise printed on a billboard, so its destination is one of four things the workspace controls:
 * a WhatsApp chat (an address built here from a number, never typed), a landing page or form of ours, or a web
 * address on a host the workspace has approved. No request parameter ever names a destination, so there is no
 * open redirect; and no server-side fetch ever follows one, so there is nothing to forge a request with. Hosts that
 * point inward (localhost, private and link-local addresses, cloud metadata) are refused outright.
 */
class DestinationGuard
{
    public const TYPES = ['whatsapp', 'landing_page', 'form', 'web'];

    public function __construct(private PhoneNormalizer $phones) {}

    /** The chat address: a number and an opening message that ends with the link's reference. */
    public function whatsappUrl(string $number, ?string $text, string $ref): string
    {
        $message = trim((string) $text);
        $message = ($message !== '' ? $message."\n" : '')."Ref: {$ref}";

        return 'https://wa.me/'.$number.'?text='.rawurlencode($message);
    }

    /** @return string  digits only, country code first */
    public function whatsappNumber(string $raw): string
    {
        $normalized = $this->phones->normalize($raw);

        if ($normalized === null) {
            throw ValidationException::withMessages(['whatsapp_number' => 'Enter a valid WhatsApp number.']);
        }

        return ltrim($normalized, '+');
    }

    public function newRef(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $ref = '';
            for ($i = 0; $i < 6; $i++) {
                $ref .= $alphabet[random_int(0, 31)];
            }
        } while (TrackingLink::withoutGlobalScopes()->withTrashed()->where('wa_ref', $ref)->exists());

        return $ref;
    }

    /** A web address a link may use, or a validation error saying why not. */
    public function web(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || ! in_array(strtolower($parts['scheme']), ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            throw ValidationException::withMessages(['destination_url' => 'Enter a full web address (https://…).']);
        }

        $host = strtolower($parts['host']);

        if (! self::hostIsPublic($host)) {
            throw ValidationException::withMessages(['destination_url' => 'This address cannot be used.']);
        }

        if (! $this->isApproved($host)) {
            throw ValidationException::withMessages(['destination_url' => 'approve_host:'.$host]);
        }

        return $url;
    }

    private function isOwnHost(string $host): bool
    {
        return in_array(strtolower($host), array_map('strtolower', array_filter([parse_url((string) config('app.url'), PHP_URL_HOST), parse_url((string) config('app.frontend_url'), PHP_URL_HOST)])), true);
    }

    /**
     * Is this host on the workspace's own list? The workspace is the active one, or the one named: a stranger's tap carries
     * no workspace, so the redirect names the link's. The list read is always exactly one workspace's.
     */
    public function isApproved(string $host, ?int $tenantId = null): bool
    {
        $host = strtolower($host);

        if ($this->isOwnHost($host)) {
            return true;
        }

        $list = $tenantId === null ? TrackingApprovedHost::query() : TrackingApprovedHost::withoutGlobalScopes()->where('tenant_id', $tenantId);

        foreach ($list->pluck('host')->all() as $approved) {
            $approved = strtolower((string) $approved);

            if ($host === $approved || str_ends_with($host, '.'.$approved)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The check made again at the moment of the redirect, so an address that was fine when saved and has been
     * taken off the list since — or a link made before the list existed — still cannot reach somewhere unsafe.
     */
    public function allowsRedirect(TrackingLink $link, string $url): bool
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        if (in_array($scheme, ['tel', 'mailto'], true)) {
            return $link->destination_type === null;   // only links made before destination types had them
        }

        if (! in_array($scheme, ['https', 'http'], true) || isset($parts['user']) || ! isset($parts['host'])) {
            return false;
        }

        // Our own pages (a landing link opens one) are ours whatever the environment calls its host.
        if ($this->isOwnHost($parts['host'])) {
            return true;
        }

        if (! self::hostIsPublic(strtolower($parts['host']))) {
            return false;
        }

        // A link of the new kind sends people only where its type says; a web link only to an approved host.
        return $link->destination_type === 'web' ? $this->isApproved($parts['host'], $link->tenant_id) : true;
    }

    public static function hostIsPublic(string $host): bool
    {
        $host = trim($host, '[]');

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || ! str_contains($host, '.') && ! str_contains($host, ':')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        // A dotted-decimal or hex number that a resolver would still read as an address (2130706433, 0x7f.1).
        return preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))*$/i', $host) !== 1;
    }
}
