<?php

namespace App\Domain\Intake;

/**
 * What of a raw payload may be kept: enough to answer "why did this arrive wrong", never a credential or a person.
 *
 * Secrets go by key name, phone numbers and emails go by key name and by shape (a phone typed into a free-text answer
 * is still a phone), long strings are cut, depth and size are bounded. A payload that still does not fit is replaced by
 * its list of keys, so the row is never a way to store an unbounded body.
 */
final class PayloadRedactor
{
    public const MAX_BYTES = 16_384;

    private const MAX_DEPTH = 6;

    private const MAX_STRING = 300;

    private const SECRET_KEY = '/secret|token|password|passwd|authorization|api[_-]?key|signature|cookie|bearer/i';

    private const PHONE_KEY = '/phone|mobile|msisdn|whatsapp|tel\b|telephone|جوال|هاتف|موبايل|رقم/iu';

    private const EMAIL_KEY = '/e[-_]?mail|بريد/iu';

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public static function redact(array $payload): array
    {
        $clean = self::walk($payload, 0);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if ($json !== false && strlen($json) <= self::MAX_BYTES) {
            return $clean;
        }

        return ['_truncated' => true, '_keys' => array_slice(array_map('strval', array_keys($payload)), 0, 60)];
    }

    private static function walk(mixed $value, int $depth): mixed
    {
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[too deep]';
            }

            $out = [];

            foreach (array_slice($value, 0, 100, true) as $key => $item) {
                $out[$key] = self::keyed((string) $key, $item, $depth);
            }

            return $out;
        }

        return self::scalar($value);
    }

    private static function keyed(string $key, mixed $item, int $depth): mixed
    {
        if (preg_match(self::SECRET_KEY, $key)) {
            return '[redacted]';
        }

        if (is_scalar($item) && preg_match(self::PHONE_KEY, $key) && preg_match('/\d{6,}/u', self::digits((string) $item))) {
            return '[phone]';
        }

        if (is_scalar($item) && preg_match(self::EMAIL_KEY, $key) && str_contains((string) $item, '@')) {
            return '[email]';
        }

        return self::walk($item, $depth + 1);
    }

    private static function scalar(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        // A number or an address typed into a free-text answer.
        // Saudi shapes (05…, 5…, 966…, 00966…) and any +international number; a long numeric id is not a phone.
        $value = self::digits($value, keep: true);
        $value = preg_replace('/(?<![\d])(?:\+?966|00966|0)?[\s-]?5[\d\s-]{8,11}(?![\d])|\+\d[\d\s-]{8,14}\d(?![\d])/u', '[phone]', $value) ?? $value;
        $value = preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', '[email]', $value) ?? $value;

        return mb_strlen($value) > self::MAX_STRING ? mb_substr($value, 0, self::MAX_STRING).'…' : $value;
    }

    /** Arabic-Indic and Persian digits as ASCII, so a number written ٠٥١٢… is still seen as a number. */
    private static function digits(string $text, bool $keep = false): string
    {
        $ascii = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);

        return $keep ? $ascii : preg_replace('/\D+/', '', $ascii);
    }
}
