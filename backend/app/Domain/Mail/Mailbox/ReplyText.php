<?php

namespace App\Domain\Mail\Mailbox;

/** The part of an email its sender wrote, without the thread they quoted under it. */
final class ReplyText
{
    public static function of(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $kept = [];

        foreach (explode("\n", $text) as $line) {
            $trim = trim($line);

            // "On Mon, 3 Mar 2026, X wrote:", Arabic clients' equivalent, Outlook's divider and a quoted block.
            if (preg_match('/^(on .{5,200} wrote:|في .{5,200} كتب.*:|-{2,}\s*(original message|forwarded message|الرسالة الأصلية).*|_{5,}|from:\s.+)$/iu', $trim) || str_starts_with($trim, '>')) {
                break;
            }

            $kept[] = $line;
        }

        $out = trim(implode("\n", $kept));

        return $out !== '' ? $out : trim($text);
    }

    /** Plain text from an HTML body, when a message has no text part. */
    public static function fromHtml(string $html): string
    {
        $html = preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>|</(p|div|li|tr)>#i', "\n", $html) ?? $html;

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
