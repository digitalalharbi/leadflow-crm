<?php

namespace App\Support;

/**
 * Takes a person's email address or phone number out of every text of a payload that goes to somebody outside the workspace.
 *
 * A campaign or form name is typed by a person, and people paste a phone or an email into it. The report built from it must not
 * carry that to a reader holding only a link. Saudi mobiles are recognised in every way the product accepts them (Latin or
 * Arabic-Indic digits, +966, 00966, a leading zero, spaces or hyphens), and any other number written with a plus sign.
 * Dates, ids and money are never touched: only a run that normalises to a phone is replaced.
 */
final class PersonalTextScrubber
{
    public const MASK = '•••';

    private const EMAIL = '/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}/u';

    private const RUN = '/\+?[0-9٠-٩][0-9٠-٩ \-]{7,18}[0-9٠-٩]/u';

    public static function text(string $text): string
    {
        $text = preg_replace(self::EMAIL, self::MASK, $text) ?? $text;

        return preg_replace_callback(self::RUN, function (array $m): string {
            $digits = preg_replace('/\D/', '', strtr($m[0], ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'])) ?? '';
            $saudi = preg_match('/^(?:00)?(?:966)?0?5\d{8}$/', $digits) === 1;
            $international = str_starts_with($m[0], '+') && strlen($digits) >= 9 && strlen($digits) <= 15;

            return $saudi || $international ? self::MASK : $m[0];
        }, $text) ?? $text;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    public static function payload(array $payload): array
    {
        return array_map(fn ($v) => is_array($v) ? self::payload($v) : (is_string($v) ? self::text($v) : $v), $payload);
    }
}
