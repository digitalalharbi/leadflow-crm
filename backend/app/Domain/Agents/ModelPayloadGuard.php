<?php

namespace App\Domain\Agents;

/**
 * What may leave the product for an outside language model.
 *
 * Owner decision (26 December 2026), binding: no spend figure, no customer's data and no sensitive commercial figure
 * goes to an outside model. Every calculation, analysis and KPI runs inside the product; a model may be handed whole
 * counts and fixed words (a rule name, a platform, a status) and nothing else. Three layers, so one mistake is not enough:
 *
 *  - {@see self::result()} turns a tool's answer into the form a model may read (counts and ids; no money, no names);
 *  - {@see self::assertCounts()} refuses a routine's facts that are anything but whole counts and fixed words;
 *  - {@see self::outgoing()} is the last gate, run on everything a brain is about to send: it masks a phone or an email
 *    that slipped into text and refuses a payload that carries a money field.
 *
 * What the person sees is built by the product from its own numbers, never from the model's copy of them.
 */
final class ModelPayloadGuard
{
    /** A key that names money or a commercial figure. */
    private const MONEY_KEY = '/spend|cost|cpl|cpql|cpa|cpm|cpc|roas|revenue|budget|price|amount|currency|income|sales_value|deal_value|_minor|ceiling|target_|profit|margin|invoice|salary|fee/i';

    /** A key that names a person, a message or a free-text title of the workspace. */
    private const NAME_KEY = '/(^|_)(name|title|body|text|note|notes|email|phone|mobile|address|message|headline|copy|caption|url|link|label|description|reason)(_|$)/i';

    /** Words that are fixed by the product, so they may travel as text. */
    private const WORD_KEYS = ['platform', 'status', 'key', 'kind', 'level', 'severity', 'metric', 'rule', 'state', 'objective', 'confidence', 'scope', 'agent', 'direction', 'stage', 'temperature', 'source', 'step', 'channel', 'outcome', 'reached', 'from', 'to', 'biggest_leak'];

    /** @var list<string> keys whose string value is an opaque identifier of the product's own */
    private const ID_KEYS = ['id', 'uuid', 'campaign_id', 'ad_id', 'lead_id', 'project_id'];

    /**
     * A tool's answer, reduced to what a model may read: whole counts, ratios of counts, identifiers and fixed words.
     * Money, names and free text are removed, not rounded or hidden: the model never holds them. The person still sees
     * the full answer, drawn by the product from its own result.
     */
    public static function result(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && (preg_match(self::MONEY_KEY, $k) === 1 || (preg_match(self::NAME_KEY, $k) === 1 && ! in_array($k, self::WORD_KEYS, true)))) {
                    continue;
                }
                $clean = self::result($v, is_string($k) ? $k : $key);
                if ($clean !== null || $v === null) {
                    $out[$k] = $clean;
                }
            }

            return $out;
        }

        if (is_string($value)) {
            $isWord = $key !== null && in_array($key, self::WORD_KEYS, true);
            $isId = $key !== null && in_array($key, self::ID_KEYS, true);

            return $isWord || $isId ? self::mask($value) : null;
        }

        return $value;
    }

    /**
     * Facts a routine may hand a model: whole counts and fixed words only, with no money-named key anywhere. Anything
     * else is refused before it is built into a request.
     *
     * @param  array<string,mixed>  $facts
     */
    public static function assertCounts(array $facts, string $path = 'facts'): void
    {
        foreach ($facts as $k => $v) {
            if (is_string($k) && preg_match(self::MONEY_KEY, $k) === 1) {
                throw new ModelPayloadRefused("{$path}.{$k} names a money figure");
            }

            if (is_array($v)) {
                self::assertCounts($v, "{$path}.{$k}");
            } elseif (is_string($v)) {
                if (! (is_string($k) && in_array($k, self::WORD_KEYS, true)) && ! is_int($k)) {
                    throw new ModelPayloadRefused("{$path}.{$k} is free text");
                }
                if (self::mask($v) !== $v) {
                    throw new ModelPayloadRefused("{$path}.{$k} carries a phone or an email");
                }
            } elseif (is_float($v)) {
                // A share or a rate is a ratio of counts; it is the percent keys that carry them, never an amount.
                if (! is_string($k) || preg_match('/percent|rate|share|days/i', $k) !== 1) {
                    throw new ModelPayloadRefused("{$path}.{$k} is a decimal that is not a ratio");
                }
            }
        }
    }

    /**
     * The last gate, over a request about to be sent. Phones and emails in text are masked; a money field in the data
     * the product itself attached (the person's own words are never searched for field names) is refused.
     *
     * @param  list<array<string,mixed>>  $system
     * @param  list<array<string,mixed>>  $messages
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>}
     */
    public static function outgoing(array $system, array $messages): array
    {
        foreach ($messages as $i => $m) {
            if (($m['role'] ?? null) !== 'user' || ! is_array($m['content'] ?? null)) {
                continue;
            }
            foreach ($m['content'] as $j => $block) {
                $text = $block['type'] ?? null;
                $field = $text === 'tool_result' ? 'content' : 'text';
                if (! is_string($block[$field] ?? null)) {
                    continue;
                }
                foreach (self::dataParts($block[$field]) as $data) {
                    if (preg_match('/"[A-Za-z_]*(?:spend|cost|cpl|cpql|cpa|cpm|cpc|roas|revenue|budget|price|currency|_minor|ceiling|profit)[A-Za-z_]*"\s*:/i', $data, $hit) === 1) {
                        throw new ModelPayloadRefused('a money field was in the data: '.trim($hit[0], ': '));
                    }
                }
                $messages[$i]['content'][$j][$field] = self::mask($block[$field]);
            }
        }

        foreach ($system as $i => $block) {
            if (is_string($block['text'] ?? null)) {
                $system[$i]['text'] = self::mask($block['text']);
            }
        }

        return [$system, $messages];
    }

    /** Phone numbers and emails typed into text stay here. */
    public static function mask(string $text): string
    {
        return preg_replace(['/[^\s@"<>]+@[^\s@"<>]+\.[^\s@"<>]+/u', '/\+?[0-9٠-٩][0-9٠-٩\s-]{7,}[0-9٠-٩]/u'], ['[email]', '[phone]'], $text) ?? '';
    }

    /** @return list<string> the text inside each <data> tag */
    private static function dataParts(string $text): array
    {
        preg_match_all('/<data>(.*?)<\/data>/su', $text, $m);

        return $m[1];
    }
}
