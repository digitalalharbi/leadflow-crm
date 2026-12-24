<?php

namespace App\Services\Whatsapp;

use App\Models\Lead;
use App\Services\Leads\PhoneNormalizer;

/**
 * The one place a customer's phone becomes the number a WhatsApp provider is given.
 *
 * Stripping everything that is not a digit turns `0551234567` into `0551234567`, which is not a number anyone can
 * message. So every send path — an immediate send, a scheduled one, a retry, a rule — goes through here first:
 * the shared normaliser decides the E.164 form (Arabic digits, trunk zeros, `00`/`+`/`966` prefixes), and then a
 * WhatsApp-specific check refuses what cannot be a WhatsApp number (a Saudi landline, a short or over-long string).
 *
 * `null` means "do not send": the caller says the lead has no usable number, and nothing reaches a provider.
 */
final class WhatsappNumber
{
    public function __construct(private PhoneNormalizer $phones) {}

    /** E.164 with the plus (+966551234567), or null when this cannot be a WhatsApp number. */
    public function e164(?string $raw): ?string
    {
        $e164 = $this->phones->normalize($raw);

        if ($e164 === null) {
            return null;
        }

        $digits = substr($e164, 1);

        // Saudi numbers on WhatsApp are mobiles: 9 digits after 966, starting with 5.
        if (str_starts_with($digits, '966')) {
            $national = substr($digits, 3);

            if (strlen($national) !== 9 || ! str_starts_with($national, '5')) {
                return null;
            }
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $e164 : null;
    }

    /** What the provider's API takes: the same number, digits only, no plus (9665XXXXXXXX). */
    public function forProvider(?string $raw): ?string
    {
        $e164 = $this->e164($raw);

        return $e164 === null ? null : substr($e164, 1);
    }

    /** The lead's stored key when it is sendable, else the number as typed, run through the same rule. */
    public function forLead(Lead $lead): ?string
    {
        return $this->e164($lead->phone_normalized ?: (string) $lead->phone);
    }
}
