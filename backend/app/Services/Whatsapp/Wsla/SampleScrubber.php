<?php

namespace App\Services\Whatsapp\Wsla;

use Illuminate\Support\Str;

/**
 * Makes a captured WSLA delivery safe to keep: the SHAPE survives (key names, nesting, value types, lengths, enumerated words),
 * the PEOPLE do not (names, numbers, message text, addresses, ids, tokens, the secret part of our own webhook address).
 *
 * This is deliberately a whitelist of what may stay, not a blacklist of what must go: the provider's field names are unknown, so a
 * blacklist of "phone" or "name" would miss whatever the real field is called. Any text value is replaced by `[text:N]` unless its
 * key is a known structural word AND the value looks like an enumerated token; ids keep only their prefix and length.
 */
class SampleScrubber
{
    /** Keys whose short, token-like string values are structure (an enum), not a person. */
    private const STRUCTURAL = [
        'type', 'kind', 'event', 'event_type', 'eventtype', 'status', 'state', 'direction', 'object', 'field', 'messagetype', 'message_type',
        'deliverystatus', 'delivery_status', 'mime', 'mimetype', 'mime_type', 'language', 'lang', 'category', 'channel', 'platform', 'source', 'action',
    ];

    private const SECRETISH = '/token|secret|authori[sz]ation|passw|signature|api[_-]?key|cookie|credential|bearer|session|csrf|hmac|otp/i';

    /** Request headers worth knowing the presence of. Their VALUES are never kept: a header can carry a token or an address. */
    public static function headerNames(array $headers): array
    {
        return collect(array_keys($headers))->map(fn ($n) => Str::limit(strtolower((string) $n), 60, ''))->sort()->values()->all();
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function scrub(array $payload): array
    {
        return $this->walk($payload, '', 0);
    }

    /** What a non-JSON body becomes: its length, nothing of it. */
    public function opaque(string $raw): array
    {
        return ['raw' => '[text:'.mb_strlen($raw).']'];
    }

    /** @return array<string,mixed>|list<mixed> */
    private function walk(array $node, string $key, int $depth): array
    {
        if ($depth > 12) {
            return ['[truncated]'];
        }

        $out = [];

        foreach ($node as $k => $v) {
            // PHP turns a numeric string key into an int; a list index is small, a number used as a key is a person.
            $name = is_int($k) ? ($k > 9999 || $k < 0 ? '[key]' : $k) : $this->safeKey((string) $k);
            $out[$name] = is_array($v) ? $this->walk($v, is_int($k) ? $key : (string) $k, $depth + 1) : $this->leaf($v, is_int($k) ? $key : (string) $k);
        }

        return $out;
    }

    /** A key is structure, but a key that IS a number or an address (some providers key a map by phone) is a person. */
    private function safeKey(string $k): string
    {
        $k = Str::limit($k, 80, '');

        return preg_match('/\d{7,}|@/', $k) === 1 ? '[key]' : $k;
    }

    private function leaf(mixed $v, string $key): mixed
    {
        if ($v === null || is_bool($v)) {
            return $v;
        }

        $lk = strtolower($key);

        if (preg_match(self::SECRETISH, $key) === 1) {
            return '[redacted]';
        }

        if (is_int($v) || is_float($v)) {
            // A timestamp or a small count is shape; a long number is an id or a phone.
            return (preg_match('/time|date|_at$|ts$|count|total|size|length/i', $key) === 1 || abs($v) < 100000) ? $v : '[number]';
        }

        $s = (string) $v;

        if (preg_match('/(^|_)id$|Id$|_ids?$|^wamid|reference|^ref$/', $key) === 1) {
            return $this->idShape($s);
        }

        if (in_array($lk, self::STRUCTURAL, true) && preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,39}$/', $s) === 1) {
            return $s;
        }

        if ($s !== '' && ctype_digit($s) && preg_match('/time|date|_at$|ts$/i', $key) === 1) {
            return $s;
        }

        return '[text:'.mb_strlen($s).']';
    }

    /** An id keeps its alphabetic prefix and its length, so a parser author can see the shape and nobody can see the id. */
    private function idShape(string $s): string
    {
        preg_match('/^[A-Za-z]{1,8}[.:_-]?/', $s, $m);

        return '[id:'.($m[0] ?? '').'…:'.strlen($s).']';
    }

    /**
     * Whether a sample still carries something personal or secret. Used by tests and by the fixture check, so a sample that is
     * placed in tests/Fixtures/wsla is proven clean by the same rule the capture uses. Looks at every string value and every key
     * (a number is shape; a string that looks like a phone, an address, a link or a token is not).
     *
     * @param  array<string,mixed>|string  $sample  a decoded sample, or JSON text
     * @return list<string> what was found
     */
    public static function leaks(array|string $sample): array
    {
        $decoded = is_string($sample) ? json_decode($sample, true) : $sample;
        $strings = [];
        self::collect(is_array($decoded) ? $decoded : [$sample], $strings);

        $found = [];

        foreach ($strings as $s) {
            $digits = preg_replace('/\D+/', '', $s) ?? '';

            if (preg_match('/(^|\D)(\+?966|0)?5\d{8}(\D|$)/', $s) === 1 || strlen($digits) >= 11 || preg_match('/\d[\s\-]\d.*\d[\s\-]\d/', $s) === 1 && strlen($digits) >= 9) {
                $found['phone_or_long_number'] = true;
            }
            if (preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $s) === 1) {
                $found['email'] = true;
            }
            if (preg_match('#https?://#i', $s) === 1) {
                $found['url'] = true;
            }
            if (stripos($s, 'wsla/webhook') !== false) {
                $found['webhook_address'] = true;
            }
            if (preg_match('/[A-Za-z0-9_\-]{32,}/', $s) === 1) {
                $found['token_like'] = true;
            }
        }

        return array_keys($found);
    }

    /** @param  array<mixed>  $node @param  list<string>  $out */
    private static function collect(array $node, array &$out): void
    {
        foreach ($node as $k => $v) {
            is_string($k) && $out[] = $k;
            is_array($v) ? self::collect($v, $out) : (is_string($v) && $out[] = $v);
        }
    }
}
