<?php

namespace App\Domain\Leads;

use App\Domain\Tracking\Forms\PhoneCountries;

/**
 * The country of a customer: what they, the form or their source said wins; the phone's international prefix is a hint only when
 * nothing was said, and which of the two it was is kept (`geo_source`). A number on a foreign SIM is not a residence, so a hint never
 * overwrites a statement. `geo_precision` is the finest level the lead has: city, region or country.
 */
final class LeadCountry
{
    public const INFERRED = 'phone_prefix_inferred';

    public const SOURCES = ['stated_form', 'stated_source', 'stated_customer', self::INFERRED];

    /** Names people write, folded: English and Arabic, for the countries the product offers. */
    private const NAMES = [
        'SA' => ['saudi arabia', 'ksa', 'السعودية', 'المملكة العربية السعودية', 'السعوديه'],
        'AE' => ['united arab emirates', 'uae', 'الإمارات', 'الامارات', 'الإمارات العربية المتحدة'],
        'KW' => ['kuwait', 'الكويت'], 'QA' => ['qatar', 'قطر'], 'BH' => ['bahrain', 'البحرين'], 'OM' => ['oman', 'عمان', 'سلطنة عمان'],
        'EG' => ['egypt', 'مصر'], 'JO' => ['jordan', 'الأردن', 'الاردن'], 'IQ' => ['iraq', 'العراق'], 'LB' => ['lebanon', 'لبنان'],
        'SY' => ['syria', 'سوريا'], 'YE' => ['yemen', 'اليمن'], 'SD' => ['sudan', 'السودان'], 'MA' => ['morocco', 'المغرب'],
        'DZ' => ['algeria', 'الجزائر'], 'TN' => ['tunisia', 'تونس'], 'LY' => ['libya', 'ليبيا'], 'PK' => ['pakistan', 'باكستان'],
        'IN' => ['india', 'الهند'], 'TR' => ['turkey', 'تركيا'], 'GB' => ['united kingdom', 'uk', 'britain', 'بريطانيا'],
        'US' => ['united states', 'usa', 'أمريكا', 'امريكا'], 'DE' => ['germany', 'ألمانيا', 'المانيا'], 'FR' => ['france', 'فرنسا'],
    ];

    /** An ISO code or a name, as the country it is, or null. */
    public static function normalize(?string $value): ?string
    {
        $v = mb_strtolower(trim((string) $value));

        if ($v === '') {
            return null;
        }

        if (preg_match('/^[a-z]{2}$/', $v) === 1 && PhoneCountries::has(strtoupper($v))) {
            return strtoupper($v);
        }

        foreach (self::NAMES as $code => $names) {
            if (in_array($v, $names, true)) {
                return $code;
            }
        }

        return null;
    }

    /** The country a number's international prefix points at (longest prefix first), or null. */
    public static function fromPhone(?string $e164): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $e164) ?? '';

        if ($digits === '' || ! str_starts_with((string) $e164, '+')) {
            return null;
        }

        $best = null;

        foreach (PhoneCountries::DIAL as $code => $dial) {
            if (str_starts_with($digits, $dial) && ($best === null || strlen($dial) > strlen(PhoneCountries::DIAL[$best]))) {
                $best = $code;
            }
        }

        return $best;
    }

    public static function precision(?string $country, ?string $region, ?string $city): ?string
    {
        return match (true) {
            $country === null => null,
            filled($city) => 'city',
            filled($region) => 'region',
            default => 'country',
        };
    }

    /**
     * @param  string|null  $stated  a country the form, the source or the customer gave
     * @param  string  $statedFrom  stated_form | stated_source | stated_customer
     * @return array{country:string, geo_source:string, geo_precision:string}|null
     */
    public static function resolve(?string $stated, string $statedFrom, ?string $phoneNormalized, ?string $region = null, ?string $city = null): ?array
    {
        $statedFrom = in_array($statedFrom, self::SOURCES, true) && $statedFrom !== self::INFERRED ? $statedFrom : 'stated_source';

        if (($code = self::normalize($stated)) !== null) {
            return ['country' => $code, 'geo_source' => $statedFrom, 'geo_precision' => self::precision($code, $region, $city)];
        }

        if (($code = self::fromPhone($phoneNormalized)) !== null) {
            return ['country' => $code, 'geo_source' => self::INFERRED, 'geo_precision' => self::precision($code, $region, $city)];
        }

        return null;
    }
}
