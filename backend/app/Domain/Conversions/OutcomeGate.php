<?php

namespace App\Domain\Conversions;

use App\Models\ConversionExport;
use App\Models\Lead;

/**
 * The one place that decides whether a recorded outcome may leave for an ad platform, and if not, why.
 *
 * Sending is OFF by default. A platform is switched on from the platform console only after the owner has
 * confirmed it accepts that event for the account type in use (AWAITING_PROVIDER_APPROVAL until then). Every
 * check that needs no network call is made here, in a fixed order, and the answer is a status plus a reason code
 * the screen can name — an outcome that was held back always says why.
 */
final class OutcomeGate
{
    public const REASON_CONSENT = 'consent_denied';

    public const REASON_NO_IDENTIFIER = 'no_identifier';

    public const REASON_CAPABILITY = 'capability_unverified';

    public const REASON_NOT_MAPPED = 'event_not_mapped';

    public const REASON_NOT_APPROVED = 'provider_not_approved';

    public const REASON_NO_CREDENTIALS = 'credentials_missing';

    public static function approved(string $platform): bool
    {
        return (bool) config("integrations.outcome_feedback.{$platform}", false);
    }

    /** Consent is read at the moment of sending, not only when the outcome was recorded: a person can refuse later. */
    public static function consentState(?Lead $lead): string
    {
        return match ($lead?->tracking_consent) {
            'denied' => 'denied',
            'granted' => 'granted',
            default => 'unknown',
        };
    }

    public static function matchable(Lead $lead): bool
    {
        return filled($lead->click_id) || filled($lead->phone_normalized) || filled($lead->email) || filled($lead->provider_lead_id);
    }

    /**
     * @param  array<string,mixed>|null  $credentials  null when only the static checks are wanted (at recording time)
     * @return array{status:string, reason:?string}
     */
    public static function evaluate(ConversionExport $export, Lead $lead, ?array $credentials = null, bool $checkCredentials = false): array
    {
        $event = $export->event;
        $platform = $export->platform;

        if (self::consentState($lead) === 'denied') {
            return ['status' => ConversionExport::BLOCKED_CONSENT, 'reason' => self::REASON_CONSENT];
        }

        if (! self::matchable($lead)) {
            return ['status' => ConversionExport::UNMATCHABLE, 'reason' => self::REASON_NO_IDENTIFIER];
        }

        if (! OutcomeCapabilities::sendable($platform, $event)) {
            return ['status' => ConversionExport::UNSUPPORTED, 'reason' => self::REASON_CAPABILITY];
        }

        if (! self::approved($platform)) {
            return ['status' => ConversionExport::AWAITING_APPROVAL, 'reason' => self::REASON_NOT_APPROVED];
        }

        if ($checkCredentials) {
            if (! app(ExporterRegistry::class)->get($platform)->isConfigured($credentials)) {
                return ['status' => ConversionExport::AWAITING_CREDENTIALS, 'reason' => self::REASON_NO_CREDENTIALS];
            }

            if (! OutcomeCapabilities::mapped($platform, $event, $credentials)) {
                return ['status' => ConversionExport::UNSUPPORTED, 'reason' => self::REASON_NOT_MAPPED];
            }
        }

        return ['status' => ConversionExport::PENDING, 'reason' => null];
    }

    /**
     * An approval that was switched on after outcomes were recorded: bring the waiting ones forward so the next
     * sweep sends them. Tenant-scoped through the model; the sweep calls it inside each tenant.
     */
    public static function promoteWaiting(): int
    {
        $promoted = 0;

        foreach (app(ExporterRegistry::class)->platforms() as $platform) {
            if (! self::approved($platform)) {
                continue;
            }

            $promoted += ConversionExport::query()->where('platform', $platform)
                ->where('status', ConversionExport::AWAITING_APPROVAL)
                ->update(['status' => ConversionExport::PENDING, 'blocked_reason' => null]);
        }

        return $promoted;
    }
}
