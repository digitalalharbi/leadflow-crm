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
    public static function for(ContactSequence $sequence, Lead $lead, ?string $agent, ?string $company): array
    {
        $footer = trim((string) $sequence->opt_out_footer) !== '' && self::footerWorks((string) $sequence->opt_out_footer)
            ? trim((string) $sequence->opt_out_footer) : self::DEFAULT_FOOTER;

        if ($lead->whatsapp_opt_out_at !== null) {
            return ['text' => null, 'footer' => $footer, 'full' => null, 'blocked' => 'opted_out'];
        }

        if (blank($lead->phone_normalized) && blank($lead->phone)) {
            return ['text' => null, 'footer' => $footer, 'full' => null, 'blocked' => 'no_phone'];
        }

        $template = trim((string) $sequence->message_template) !== '' ? (string) $sequence->message_template : self::DEFAULT_TEMPLATE;
        $text = self::fill($template, [
            'name' => self::givenName($lead->first_name ?: $lead->full_name),
            'agent' => $agent,
            'company' => $company,
            'project' => $lead->project?->name,
            'city' => $lead->city,
        ]);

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
