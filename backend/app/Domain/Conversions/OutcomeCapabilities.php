<?php

namespace App\Domain\Conversions;

/**
 * What each ad platform may be told, per event — written down so nobody has to assume it.
 *
 * Four states, and only the first two can ever be sent:
 *  - supported    the platform documents this event for offline / CRM feedback;
 *  - conditional  it works only once the workspace has mapped the event to something on the platform
 *                 (a conversion action, a conversion rule, a pixel event) — see `needs`;
 *  - unverified   the event name or the account type has not been confirmed against the platform's own
 *                 documentation, so it is never sent (the old code assumed it);
 *  - unsupported  the platform has no such concept.
 *
 * This table is a statement of what has been confirmed, not of what a platform might accept. Moving a
 * pair to `supported` is a code change that names its source, never a setting.
 */
final class OutcomeCapabilities
{
    public const SUPPORTED = 'supported';

    public const CONDITIONAL = 'conditional';

    public const UNVERIFIED = 'unverified';

    public const UNSUPPORTED = 'unsupported';

    /**
     * platform => [state, what the workspace must have, account note]
     *
     * @var array<string, array{state:string, needs:?string, note:string}>
     */
    private const MATRIX = [
        'meta' => ['state' => self::SUPPORTED, 'needs' => null, 'note' => 'dataset_with_capi_token'],
        'google_ads' => ['state' => self::CONDITIONAL, 'needs' => 'conversion_action', 'note' => 'offline_import_and_developer_token'],
        'linkedin' => ['state' => self::CONDITIONAL, 'needs' => 'conversion_rule', 'note' => 'conversion_rule_per_event'],
        'x' => ['state' => self::CONDITIONAL, 'needs' => 'pixel_event', 'note' => 'pixel_event_per_event'],
        'tiktok' => ['state' => self::UNVERIFIED, 'needs' => null, 'note' => 'event_names_not_confirmed'],
        'snapchat' => ['state' => self::UNVERIFIED, 'needs' => null, 'note' => 'event_names_not_confirmed'],
    ];

    /** @return array{state:string, needs:?string, note:string} */
    public static function for(string $platform, ConversionEvent $event): array
    {
        return self::MATRIX[$platform] ?? ['state' => self::UNSUPPORTED, 'needs' => null, 'note' => 'no_exporter'];
    }

    /**
     * The credential key that carries the mapping for a conditional pair, or null when none is needed.
     * Google Ads keeps its original single `conversion_action_id` as the action for a sale.
     */
    public static function mappingKey(string $platform, ConversionEvent $event): ?string
    {
        return match ($platform) {
            'google_ads' => 'conversion_action_'.$event->value,
            'linkedin' => 'conversion_'.$event->value,
            'x' => 'event_'.$event->value,
            default => null,
        };
    }

    /** Is the event mapped for this workspace? Only meaningful for a conditional pair. */
    public static function mapped(string $platform, ConversionEvent $event, ?array $credentials): bool
    {
        $key = self::mappingKey($platform, $event);

        if ($key === null) {
            return true;
        }

        if (filled($credentials[$key] ?? null)) {
            return true;
        }

        return $platform === 'google_ads' && $event === ConversionEvent::Won && filled($credentials['conversion_action_id'] ?? null);
    }

    public static function sendable(string $platform, ConversionEvent $event): bool
    {
        return in_array(self::for($platform, $event)['state'], [self::SUPPORTED, self::CONDITIONAL], true);
    }

    /** The whole table, for the screen. @return list<array<string,mixed>> */
    public static function matrix(): array
    {
        return array_map(function (string $platform) {
            return [
                'platform' => $platform,
                'approved' => OutcomeGate::approved($platform),
                'note' => self::MATRIX[$platform]['note'],
                'needs' => self::MATRIX[$platform]['needs'],
                'events' => collect(ConversionEvent::cases())->mapWithKeys(fn (ConversionEvent $e) => [$e->value => self::for($platform, $e)['state']])->all(),
            ];
        }, array_keys(self::MATRIX));
    }
}
