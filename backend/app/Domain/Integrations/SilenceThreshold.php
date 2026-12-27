<?php

namespace App\Domain\Integrations;

use App\Enums\IntegrationProvider;

/**
 * How long a push source may stay quiet before it counts as silent. Not one fixed number: a form that gets a lead an
 * hour and a form that gets a lead a week are not late at the same moment.
 *
 * Order of authority, first that applies:
 *   1. the owner's own number for this source (`config.silent_after_hours`), clamped to a sane range;
 *   2. its measured arrival rate over the last 30 days: five typical gaps, so a source that sends hourly is silent
 *      after hours and one that sends weekly is not called silent after a week;
 *   3. a default for its type, when there are too few arrivals to measure a rate.
 * The result never goes under the type's floor (a busy source is not alarmed by one quiet night) nor over the cap.
 */
final class SilenceThreshold
{
    public const WINDOW_DAYS = 30;

    /** Fewer arrivals than this in the window and the rate is a guess: the type's default decides. */
    public const MIN_SAMPLES = 5;

    public const GAPS_TOLERATED = 5;

    public const CAP_HOURS = 24 * 45;

    public const OWNER_MIN_HOURS = 1;

    /** The owner's own number for this source, clamped, or null when none is set (the measured rate or the type's default decides). */
    public static function ownerHours(array $config): ?int
    {
        $owner = $config['silent_after_hours'] ?? null;

        return is_numeric($owner) && (int) $owner >= self::OWNER_MIN_HOURS ? min((int) $owner, self::CAP_HOURS) : null;
    }

    /** @return int hours of quiet after which the source is silent */
    public static function hours(IntegrationProvider $provider, array $config, int $arrivalsInWindow): int
    {
        $owner = $config['silent_after_hours'] ?? null;
        if (is_numeric($owner) && (int) $owner >= self::OWNER_MIN_HOURS) {
            return min((int) $owner, self::CAP_HOURS);
        }

        [$floor, $default] = self::typeBounds($provider);

        if ($arrivalsInWindow < self::MIN_SAMPLES) {
            return $default;
        }

        $gapHours = (self::WINDOW_DAYS * 24) / $arrivalsInWindow;

        return (int) max($floor, min(self::CAP_HOURS, ceil($gapHours * self::GAPS_TOLERATED)));
    }

    /**
     * The same rule for an inbound channel (WhatsApp, email) that is not an integration row: the owner's number, else five
     * typical gaps of its own rate, else a default. People write when they like, so both stay patient.
     */
    public static function forChannel(string $channel, ?int $owner, int $arrivalsInWindow): int
    {
        if ($owner !== null && $owner >= self::OWNER_MIN_HOURS) {
            return min($owner, self::CAP_HOURS);
        }

        [$floor, $default] = $channel === 'whatsapp' ? [24, 72] : [48, 168];

        if ($arrivalsInWindow < self::MIN_SAMPLES) {
            return $default;
        }

        return (int) max($floor, min(self::CAP_HOURS, ceil(((self::WINDOW_DAYS * 24) / $arrivalsInWindow) * self::GAPS_TOLERATED)));
    }

    /**
     * Floor and default, in hours, per kind of source. Forms and webhooks fire on a person's action, so they can be quiet
     * longer than a spreadsheet someone fills in by hand or an ad platform that delivers every few minutes.
     *
     * @return array{0:int,1:int}
     */
    private static function typeBounds(IntegrationProvider $provider): array
    {
        return match ($provider) {
            // Ad platforms push leads as they come: a day of nothing is already a signal.
            IntegrationProvider::Meta, IntegrationProvider::TikTok, IntegrationProvider::Snapchat,
            IntegrationProvider::GoogleAds, IntegrationProvider::LinkedIn, IntegrationProvider::X => [24, 72],
            // A person's action on a site or a form.
            IntegrationProvider::LandingForm, IntegrationProvider::GenericWebhook => [48, 168],
            // Filled in by hand, or imported on demand.
            IntegrationProvider::GoogleSheets, IntegrationProvider::CsvImport, IntegrationProvider::Manual => [72, 336],
            default => [48, 168],
        };
    }
}
