<?php

namespace App\Domain\Tracking;

use Illuminate\Support\Arr;

/**
 * Reads the attribution facts out of a payload, whatever the source called them.
 *
 * Every platform, Zapier zap and sheet spells "which campaign" its own way: `Campaign Name`, `campaignId`,
 * `ad-squad-name`, `lead.ad_squad_id`, `Ad Squad ID`. A lookup that only lower-cased the key matched the
 * snake_case spelling and dropped the rest — the lead was stored, the campaign was lost, and the lead then
 * read as a paid lead with nothing about its campaign. Keys are folded here (case, camelCase, spaces, hyphens,
 * dots) before they are compared, so one table of names serves the webhook, the pull and the backfill.
 *
 * Nothing is invented: a value is only ever copied from a key the payload really carried.
 */
final class AttributionKeys
{
    /** Lead columns this reads, in the order they are filled. */
    public const FIELDS = [
        'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name',
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'click_id',
    ];

    /** Folded name => the field it is. Folded form: lowercase, words joined by one underscore. */
    private const NAMES = [
        'campaign_id' => 'campaign_id', 'campaignid' => 'campaign_id', 'campaign_identifier' => 'campaign_id', 'utm_campaign_id' => 'campaign_id',
        'campaign_name' => 'campaign_name', 'campaign' => 'campaign_name', 'campaign_title' => 'campaign_name', 'campaignname' => 'campaign_name',
        'اسم_الحملة' => 'campaign_name', 'الحملة' => 'campaign_name', 'معرف_الحملة' => 'campaign_id',

        'adset_id' => 'adset_id', 'ad_set_id' => 'adset_id', 'adsetid' => 'adset_id', 'ad_squad_id' => 'adset_id', 'adsquad_id' => 'adset_id', 'ad_group_id' => 'adset_id', 'adgroup_id' => 'adset_id',
        'adset_name' => 'adset_name', 'ad_set_name' => 'adset_name', 'ad_set' => 'adset_name', 'adset' => 'adset_name', 'ad_squad_name' => 'adset_name', 'adsquad_name' => 'adset_name',
        'ad_group_name' => 'adset_name', 'adgroup_name' => 'adset_name', 'ad_group' => 'adset_name', 'المجموعة_الاعلانية' => 'adset_name',

        'ad_id' => 'ad_id', 'adid' => 'ad_id', 'creative_id' => 'ad_id', 'ad_creative_id' => 'ad_id',
        'ad_name' => 'ad_name', 'ad' => 'ad_name', 'adname' => 'ad_name', 'creative_name' => 'ad_name', 'ad_creative_name' => 'ad_name', 'creative' => 'ad_name', 'اسم_الاعلان' => 'ad_name', 'الاعلان' => 'ad_name',

        'form_id' => 'form_id', 'formid' => 'form_id', 'lead_form_id' => 'form_id', 'lead_gen_form_id' => 'form_id', 'leadgen_form_id' => 'form_id', 'instant_form_id' => 'form_id',
        'form_name' => 'form_name', 'form' => 'form_name', 'lead_form_name' => 'form_name', 'lead_gen_form_name' => 'form_name', 'lead_form' => 'form_name',

        'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign', 'utm_term' => 'utm_term', 'utm_content' => 'utm_content',
    ];

    /**
     * Keys a payload uses for the media asset itself (the video or the image), never for the ad: `creative_id` stays an ad
     * id above. Only these exact spellings count; nothing is guessed from a name, a url or a position.
     */
    private const ASSET_NAMES = ['asset_id', 'creative_asset_id', 'video_id', 'image_id', 'image_hash', 'media_id'];

    /** A UTM campaign is the campaign's name when the source gave no other: a fallback, never the other way round. */
    private const FALLBACK = ['campaign_name' => 'utm_campaign'];

    /** `Campaign Name`, `campaignId`, `ad-squad-name`, `Lead.Ad_Squad_ID` -> `campaign_name`, `campaign_id`, `ad_squad_name`, … */
    public static function fold(string $key): string
    {
        $key = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', trim($key)) ?? $key;
        $key = mb_strtolower($key);
        $key = preg_replace('/[^\p{L}\p{N}]+/u', '_', $key) ?? $key;

        return trim($key, '_');
    }

    /** The field a payload key is, or null when it is none of them. $mapping is a tenant's own `{ incoming key: field }`. */
    public static function field(string $key, array $mapping = []): ?string
    {
        $mapped = $mapping[$key] ?? $mapping[mb_strtolower($key)] ?? null;

        if (is_string($mapped) && in_array($mapped, self::FIELDS, true)) {
            return $mapped;
        }

        return self::NAMES[self::fold($key)] ?? null;
    }

    /**
     * The attribution facts a payload carries.
     *
     * Top-level keys win over nested ones, and the first non-blank value for a field stands. A Meta-style
     * `field_data` list is read as answers.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<string,string>  $mapping
     * @return array<string,string>
     */
    public static function extract(array $payload, array $mapping = []): array
    {
        $found = [];

        foreach (self::scalars($payload) as $key => $value) {
            $field = self::field((string) $key, $mapping);

            if ($field === null || isset($found[$field])) {
                continue;
            }

            $text = trim((string) $value);

            if ($text !== '' && $text !== '—') {
                $found[$field] = mb_substr($text, 0, 255);
            }
        }

        $click = ClickIds::primary(ClickIds::from(array_filter(self::scalars($payload), 'is_string')));

        if ($click !== null && ! isset($found['click_id'])) {
            $found['click_id'] = mb_substr($click, 0, 255);
        }

        foreach (self::FALLBACK as $field => $from) {
            if (! isset($found[$field]) && isset($found[$from])) {
                $found[$field] = $found[$from];
            }
        }

        return $found;
    }

    /** The provider's id of the media asset a payload names, or null when it names none. Copied as sent, never inferred. */
    public static function asset(array $payload): ?string
    {
        foreach (self::scalars($payload) as $key => $value) {
            if (in_array(self::fold((string) $key), self::ASSET_NAMES, true)) {
                $text = trim((string) $value);

                if ($text !== '' && $text !== '—') {
                    return mb_substr($text, 0, 191);
                }
            }
        }

        return null;
    }

    /** Scalar values by key: top level first, then answer lists, then nested keys (dot-flattened, the leaf also offered). @return array<string,scalar> */
    private static function scalars(array $payload): array
    {
        $out = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $out[$key] ??= $value;
            }
        }

        foreach ((array) ($payload['field_data'] ?? $payload['form_response'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = $row['name'] ?? $row['key'] ?? null;
            $value = Arr::get($row, 'values.0') ?? Arr::get($row, 'value');

            if (is_string($name) && is_scalar($value)) {
                $out[$name] ??= $value;
            }
        }

        foreach (Arr::dot($payload) as $key => $value) {
            if (! is_string($key) || ! is_scalar($value)) {
                continue;
            }

            $out[$key] ??= $value;

            if (str_contains($key, '.')) {
                $out[substr($key, strrpos($key, '.') + 1)] ??= $value;
            }
        }

        return $out;
    }
}
