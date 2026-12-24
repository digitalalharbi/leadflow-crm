<?php

namespace App\Domain\Sequences;

use App\Domain\Privacy\SuppressionList;
use App\Models\ContactSequence;
use App\Models\Lead;

/**
 * The WhatsApp text a rep is offered at a contact attempt, and the opt-out line that always ends it.
 *
 * Nothing is sent from here: it is words handed to a person, who opens WhatsApp and presses send. Rules only, no AI.
 * The footer is not optional: a customer must always be able to say "stop", and the word the footer asks for is one
 * the inbound processor really treats as a stop ({@see SuppressionList::isStopMessage()}). A lead who already
 * opted out of WhatsApp is offered nothing, so the rep is not tempted to message somebody who said no.
 */
final class SequenceMessage
{
    public const DEFAULT_TEMPLATE = 'السلام عليكم {{name}}، معك {{agent}} من {{company}}. وصلنا طلبك بخصوص {{project}}، متى يناسبك نتواصل معك؟';

    public const DEFAULT_FOOTER = 'للإيقاف أرسل: إيقاف';

    public const MAX_TEMPLATE = 600;

    public const MAX_FOOTER = 160;

    /** The only placeholders a template may carry: each one has a real value behind it at send time. */
    public const PLACEHOLDERS = ['name', 'agent', 'company', 'project', 'city'];

    /** @return list<string> the placeholders in a template that nothing can fill (a typo like {{nmae}}). */
    public static function unknownPlaceholders(?string $template): array
    {
        preg_match_all('/\{\{\s*([^{}\s]*)\s*\}\}/u', (string) $template, $found);

        return array_values(array_unique(array_filter(array_map('strtolower', $found[1]), fn (string $key) => ! in_array($key, self::PLACEHOLDERS, true))));
    }

    /** Whether an opt-out line tells the customer a word that really stops messages. */
    public static function footerWorks(string $footer): bool
    {
        $text = mb_strtolower($footer);

        foreach (SuppressionList::stopWords() as $word) {
            if (mb_strlen($word) >= 4 && str_contains($text, mb_strtolower($word))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{text:?string, footer:string, full:?string, blocked:?string}
     */
    public static function for(ContactSequence $sequence, Lead $lead, ?string $agent, ?string $company, int $attempt = 1): array
    {
        $footer = trim((string) $sequence->opt_out_footer) !== '' && self::footerWorks((string) $sequence->opt_out_footer)
            ? trim((string) $sequence->opt_out_footer) : self::DEFAULT_FOOTER;

        if ($lead->whatsapp_opt_out_at !== null) {
            return ['text' => null, 'footer' => $footer, 'full' => null, 'blocked' => 'opted_out'];
        }

        if (blank($lead->phone_normalized) && blank($lead->phone)) {
            return ['text' => null, 'footer' => $footer, 'full' => null, 'blocked' => 'no_phone'];
        }

        // This attempt's own wording, else the sequence's general one, else the product's.
        $template = $sequence->messageForAttempt($attempt) ?? (trim((string) $sequence->message_template) !== '' ? (string) $sequence->message_template : self::DEFAULT_TEMPLATE);
        $text = self::fill($template, [
            'name' => self::givenName($lead->first_name ?: $lead->full_name),
            'agent' => $agent,
            'company' => $company,
            'project' => $lead->project?->name,
            'city' => $lead->city,
        ]);

        // Nothing honest left to say once the unfillable parts are dropped: offer nothing rather than a stub of words.
        if (mb_strlen($text) < 4 || str_contains($text, '{{') || str_contains($text, '}}')) {
            return ['text' => null, 'footer' => $footer, 'full' => null, 'blocked' => 'unfilled'];
        }

        return ['text' => $text, 'footer' => $footer, 'full' => $text."\n\n".$footer, 'blocked' => null];
    }

    /** A placeholder nothing honest can fill is dropped, never sent as braces. */
    private static function fill(string $template, array $values): string
    {
        $out = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', fn (array $m) => (string) ($values[strtolower($m[1])] ?? ''), $template) ?? $template;
        $out = preg_replace('/\{\{[^}\n]*\}?\}?/u', '', $out) ?? $out;
        $out = preg_replace('/[ \t]{2,}/u', ' ', $out) ?? $out;

        return trim((string) preg_replace('/\s+([،.!؟?])/u', '$1', $out));
    }

    private static function givenName(?string $name): ?string
    {
        $first = preg_split('/\s+/u', trim((string) $name), 2)[0] ?? '';

        return preg_match('/^\p{L}/u', $first) === 1 ? $first : null;
    }
}
