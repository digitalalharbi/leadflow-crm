<?php

namespace App\Domain\Tracking;

/**
 * What each source can and cannot tell us about where a lead came from.
 *
 * The one list the rest of tracking reasons from. A lead is called "missing something" only when its
 * platform actually supplies that thing; a capability is never assumed.
 *
 *   yes      the product asks for it or reads it from the platform's own payload
 *   partial  only when the account is set up for it (a column in the sheet, a macro in the link, a mapping)
 *   no       the source cannot carry it
 *
 * Fields: `campaign`, `adset`, `ad`, `form` (which instant form), `lead_id` (the platform's id for the
 * lead), `click_id` (gclid, fbclid, ttclid, sccid…) and `utm`.
 */
final class PlatformCapabilities
{
    public const FIELDS = ['campaign', 'adset', 'ad', 'form', 'lead_id', 'click_id', 'utm'];

    /** Platforms that are paid: a lead from one of them with no campaign at all is a real gap. */
    public const PAID = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x'];

    /** Lead.platform values that belong to each source key. */
    private const ALIASES = [
        'meta' => ['meta', 'facebook', 'instagram'],
        'tiktok' => ['tiktok'],
        'snapchat' => ['snapchat', 'snap'],
        'google_ads' => ['google_ads', 'google'],
        'linkedin' => ['linkedin'],
        'x' => ['x', 'twitter'],
        'google_sheets' => ['google_sheets'],
        'webhook' => ['webhook'],
        'landing_page' => ['landing_page', 'website'],
        'whatsapp' => ['whatsapp'],
    ];

    private const MATRIX = [
        // Meta's lead API is asked for all of these (MetaLeadProvider::formLeads); an instant form carries no UTM and no click id.
        'meta' => ['campaign' => 'yes', 'adset' => 'yes', 'ad' => 'yes', 'form' => 'yes', 'lead_id' => 'yes', 'click_id' => 'no', 'utm' => 'no'],
        // Snapchat's signed lead webhook always carries campaign, ad squad, ad and form ids and names (developers.snap.com, Lead Generation Ads Guide,
        // read 2026-12-24); a Snapchat lead with no campaign therefore came by another road (a sheet, Zapier, a file), not by that webhook.
        // TikTok and Snapchat: what arrives depends on how the form is delivered (API pull, webhook, sheet), so nothing is promised.
        'tiktok' => ['campaign' => 'partial', 'adset' => 'partial', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'partial', 'click_id' => 'no', 'utm' => 'no'],
        'snapchat' => ['campaign' => 'partial', 'adset' => 'partial', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'partial', 'click_id' => 'no', 'utm' => 'no'],
        'google_ads' => ['campaign' => 'partial', 'adset' => 'partial', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'partial', 'click_id' => 'partial', 'utm' => 'no'],
        'linkedin' => ['campaign' => 'partial', 'adset' => 'no', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'partial', 'click_id' => 'no', 'utm' => 'no'],
        'x' => ['campaign' => 'partial', 'adset' => 'no', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'no', 'click_id' => 'partial', 'utm' => 'no'],
        // Our own sources: whatever the sheet or the caller sends, and nothing that was not in it.
        'google_sheets' => ['campaign' => 'partial', 'adset' => 'partial', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'partial', 'click_id' => 'partial', 'utm' => 'partial'],
        'webhook' => ['campaign' => 'partial', 'adset' => 'partial', 'ad' => 'partial', 'form' => 'partial', 'lead_id' => 'partial', 'click_id' => 'partial', 'utm' => 'partial'],
        // Our landing page opens through a tracking link: the link names the campaign and ad, the page keeps UTMs and click ids.
        'landing_page' => ['campaign' => 'yes', 'adset' => 'no', 'ad' => 'yes', 'form' => 'yes', 'lead_id' => 'no', 'click_id' => 'yes', 'utm' => 'yes'],
        // A chat opened from an ad or a number: only our own reference code can say more.
        'whatsapp' => ['campaign' => 'partial', 'adset' => 'no', 'ad' => 'partial', 'form' => 'no', 'lead_id' => 'no', 'click_id' => 'no', 'utm' => 'no'],
    ];

    /** The provider whose own API or notification brings a platform's leads in. */
    private const NATIVE_PROVIDER = ['meta' => 'meta', 'tiktok' => 'tiktok', 'snapchat' => 'snapchat', 'google_ads' => 'google_ads', 'linkedin' => 'linkedin'];

    /** @return array<string,array<string,string>> */
    public static function matrix(): array
    {
        return self::MATRIX;
    }

    /** The source key a lead's platform value belongs to, or null for a value the list does not know. */
    public static function sourceOf(?string $platform): ?string
    {
        $platform = strtolower(trim((string) $platform));

        foreach (self::ALIASES as $source => $values) {
            if (in_array($platform, $values, true)) {
                return $source;
            }
        }

        return null;
    }

    /** What platforms call themselves in a payload, written as the product's own platform value; an unknown value stays as it came. */
    public static function normalise(?string $platform): ?string
    {
        if ($platform === null || trim($platform) === '') {
            return $platform;
        }

        return match (strtolower(trim($platform))) {
            'fb' => 'facebook',
            'ig' => 'instagram',
            'an', 'msg', 'messenger', 'audience_network' => 'meta',
            'snap' => 'snapchat',
            'tik_tok', 'tik tok' => 'tiktok',
            'google', 'adwords' => 'google_ads',
            'twitter' => 'x',
            default => $platform,
        };
    }

    /** @return list<string> every lead.platform value of the paid platforms */
    public static function paidValues(): array
    {
        return array_values(array_merge(...array_map(fn (string $p) => self::ALIASES[$p], self::PAID)));
    }

    /** @return list<string> every lead.platform value of a source key */
    public static function valuesOf(string $source): array
    {
        return self::ALIASES[$source] ?? [];
    }

    public static function isPaid(?string $source): bool
    {
        return $source !== null && in_array($source, self::PAID, true);
    }

    public static function can(string $source, string $field): string
    {
        return self::MATRIX[$source][$field] ?? 'no';
    }

    /**
     * The one thing to do about a paid platform's leads that arrived with no campaign.
     *
     *   reconnect    the platform's own pipe is meant to carry it (`yes`) and the lead came through it
     *   create_link  otherwise: the only way to know is a tracking link per ad
     *
     * @param  string  $provider  the lead's provider value
     */
    public static function actionFor(string $source, string $provider): string
    {
        return self::can($source, 'campaign') === 'yes' && (self::NATIVE_PROVIDER[$source] ?? null) === $provider ? 'reconnect' : 'create_link';
    }

    /** The fields of campaign, ad set and ad that the source can carry at all — what a missing lead is missing. @return list<string> */
    public static function lacksFor(string $source): array
    {
        return array_values(array_filter(['campaign', 'adset', 'ad'], fn (string $f) => self::can($source, $f) !== 'no'));
    }
}
