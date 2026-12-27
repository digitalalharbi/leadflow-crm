<?php

namespace App\Domain\Tracking;

/**
 * What an ad platform can write into a link when someone taps the ad: its campaign, ad set and ad, by id and by name. Each platform
 * has its own spelling of those placeholders ("macros"); the link carries them under fixed keys of ours (`mt_campaign_id`…), the click
 * keeps them, and the customer who came through that click gets them (Attribution::attachLead). A placeholder the platform did not
 * replace, or one it does not offer, is absent — never a zero and never the raw placeholder.
 *
 * Spellings are taken from each platform's own documentation (checked 27 Dec 2026). What the documentation does not give is listed
 * as unconfirmed and left out of the template rather than guessed:
 *  - Meta: {{campaign.id}} {{adset.id}} {{ad.id}} {{campaign.name}} {{adset.name}} {{ad.name}}  (Meta developer docs, URL tags)
 *  - TikTok: __CAMPAIGN_ID__ __CAMPAIGN_NAME__ __AID__ __AID_NAME__ __CID__ __CID_NAME__  (TikTok help, UTM parameters). The ad id of
 *    upgraded Smart+ campaigns is __ADID_V2__ instead; that the creative id equals the ad id is not confirmed.
 *  - Snapchat: {{campaign.id}} {{campaign.name}} {{adSet.id}} {{adSet.name}} {{ad.id}} (third-party Snap macro guides; no ad-name macro found).
 *  - Google Ads (ValueTrack): {campaignid} {adgroupid} {creative}; Google gives no campaign or ad group name.
 *  - LinkedIn: not URL text; named values of the API's `dynamicValueParameters` (CAMPAIGN_GROUP_ID, CAMPAIGN_ID, CREATIVE_ID, names; the
 *    creative name only from API version 202606). Mapping LinkedIn's campaign group to our campaign, its campaign to our ad set and its
 *    creative to our ad is our reading, not LinkedIn's.
 *  - X: no macro found in documentation: nothing is offered.
 */
final class AdMacros
{
    /** What a click keeps, by the key the link carries it under. */
    public const KEYS = [
        'campaign_id' => 'mt_campaign_id', 'campaign_name' => 'mt_campaign_name',
        'adset_id' => 'mt_adset_id', 'adset_name' => 'mt_adset_name',
        'ad_id' => 'mt_ad_id', 'ad_name' => 'mt_ad_name',
    ];

    /** @var array<string, array{kind:string, macros:array<string,string>}> */
    private const CATALOG = [
        'meta' => ['kind' => 'query', 'macros' => ['campaign_id' => '{{campaign.id}}', 'campaign_name' => '{{campaign.name}}', 'adset_id' => '{{adset.id}}', 'adset_name' => '{{adset.name}}', 'ad_id' => '{{ad.id}}', 'ad_name' => '{{ad.name}}']],
        'tiktok' => ['kind' => 'query', 'macros' => ['campaign_id' => '__CAMPAIGN_ID__', 'campaign_name' => '__CAMPAIGN_NAME__', 'adset_id' => '__AID__', 'adset_name' => '__AID_NAME__', 'ad_id' => '__CID__', 'ad_name' => '__CID_NAME__']],
        'snapchat' => ['kind' => 'query', 'macros' => ['campaign_id' => '{{campaign.id}}', 'campaign_name' => '{{campaign.name}}', 'adset_id' => '{{adSet.id}}', 'adset_name' => '{{adSet.name}}', 'ad_id' => '{{ad.id}}']],
        'google' => ['kind' => 'query', 'macros' => ['campaign_id' => '{campaignid}', 'adset_id' => '{adgroupid}', 'ad_id' => '{creative}']],
        'linkedin' => ['kind' => 'api', 'macros' => ['campaign_id' => 'CAMPAIGN_GROUP_ID', 'campaign_name' => 'CAMPAIGN_GROUP_NAME', 'adset_id' => 'CAMPAIGN_ID', 'adset_name' => 'CAMPAIGN_NAME', 'ad_id' => 'CREATIVE_ID', 'ad_name' => 'CREATIVE_NAME']],
        'x' => ['kind' => 'query', 'macros' => []],
    ];

    /** Platforms with a template, in the order they are offered. @return list<string> */
    public static function platforms(): array
    {
        return array_keys(self::CATALOG);
    }

    /**
     * The template for one platform: the parameters to add to the ad's link (or, for LinkedIn, the named values to set through its API),
     * each field with its placeholder, and which fields the documentation does not confirm.
     *
     * @return array{platform:string, kind:string, params:?string, fields:array<string,array{param:string, macro:string}>, unconfirmed:list<string>}|null
     */
    public static function template(string $platform): ?array
    {
        $def = self::CATALOG[$platform] ?? null;

        if ($def === null) {
            return null;
        }

        $fields = [];

        foreach ($def['macros'] as $field => $macro) {
            $fields[$field] = ['param' => self::KEYS[$field], 'macro' => $macro];
        }

        return [
            'platform' => $platform, 'kind' => $def['kind'],
            'params' => $def['kind'] === 'query' && $fields !== [] ? implode('&', array_map(fn ($f) => $f['param'].'='.$f['macro'], $fields)) : null,
            'fields' => $fields,
            'unconfirmed' => array_values(array_diff(array_keys(self::KEYS), array_keys($fields))),
        ];
    }

    /**
     * What a click's address carried, cleaned: only our keys, trimmed, bounded, and never a placeholder the platform left unreplaced.
     *
     * @param  array<string,mixed>  $query
     * @return array<string,string> field → value (absent fields are not in the array)
     */
    public static function fromQuery(array $query): array
    {
        $out = [];

        foreach (self::KEYS as $field => $param) {
            $value = $query[$param] ?? null;

            if (! is_string($value)) {
                continue;
            }

            $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value));

            if ($value === '' || mb_strlen($value) > 160 || self::isPlaceholder($value)) {
                continue;
            }

            $out[$field] = $value;
        }

        return $out;
    }

    /** `{{x.y}}`, `{x}`, `__X__` or a bare macro name left in place means the platform did not fill it in. */
    private static function isPlaceholder(string $value): bool
    {
        return preg_match('/^(\{\{?[A-Za-z_.]+\}?\}|__[A-Z0-9_]+__|\[[A-Za-z_.]+\])$/', $value) === 1
            || str_contains($value, '{{') || preg_match('/^__[A-Z0-9_]+__$/', $value) === 1;
    }
}
