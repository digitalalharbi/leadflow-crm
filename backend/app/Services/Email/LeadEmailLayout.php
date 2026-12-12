<?php

namespace App\Services\Email;

use App\Models\Tenant;

/**
 * The page a customer reads: the company's own logo and colour around the words, and one button when there is
 * something to press. Every value a person typed is escaped by the view; a colour or address that is not one is
 * left out rather than written into the page.
 */
class LeadEmailLayout
{
    public const DEFAULT_ACCENT = '#1D5E52';

    public const BLOCKS = ['heading', 'text', 'button', 'image', 'divider'];

    /**
     * @param  string  $bodyHtml  already escaped, links already tracked
     * @param  array<string,mixed>  $design
     */
    public function render(string $bodyHtml, array $design, ?Tenant $tenant, string $company, ?string $buttonHref = null, ?string $footerHtml = null): string
    {
        $branding = $tenant?->branding;
        $logo = (string) ($branding?->logo_url ?? '');

        return view('emails.lead', [
            'company' => $company,
            'accent' => self::colour($design['accent'] ?? null) ?? self::colour($branding?->primary_color) ?? self::DEFAULT_ACCENT,
            'logo' => ($design['show_logo'] ?? true) && preg_match('#^https://#i', $logo) === 1 ? $logo : null,
            'heading' => trim((string) ($design['heading'] ?? '')),
            'bodyHtml' => $bodyHtml,
            'buttonLabel' => trim((string) ($design['button_label'] ?? '')),
            'buttonHref' => $buttonHref,
            'footerHtml' => $footerHtml,
            'blocks' => self::blocks($design['blocks'] ?? null),
        ])->render();
    }

    /**
     * The writer's parts, in their order, minus any that would render as nothing or point somewhere unsafe.
     *
     * @return list<array{type:string, text:string, url:?string}>
     */
    private static function blocks(mixed $blocks): array
    {
        $clean = [];

        foreach (is_array($blocks) ? $blocks : [] as $block) {
            $type = (string) ($block['type'] ?? '');
            $text = trim((string) ($block['text'] ?? ''));
            $url = preg_match($type === 'image' ? '#^https://#i' : '#^https?://#i', (string) ($block['url'] ?? '')) === 1 ? (string) $block['url'] : null;
            $shows = match ($type) {
                'heading', 'text' => $text !== '',
                'button' => $text !== '' && $url !== null,
                'image' => $url !== null,
                'divider' => true,
                default => false,
            };

            if ($shows) {
                $clean[] = ['type' => $type, 'text' => $text, 'url' => $url];
            }
        }

        return $clean;
    }

    /** Fills the placeholders in every part a person typed. */
    public static function filled(array $design, callable $fill): array
    {
        foreach (['heading', 'button_label'] as $key) {
            if (filled($design[$key] ?? null)) {
                $design[$key] = $fill((string) $design[$key]);
            }
        }

        foreach ((array) ($design['blocks'] ?? []) as $i => $block) {
            if (filled($block['text'] ?? null)) {
                $design['blocks'][$i]['text'] = $fill((string) $block['text']);
            }
        }

        return $design;
    }

    private static function colour(?string $value): ?string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', (string) $value) === 1 ? $value : null;
    }
}
