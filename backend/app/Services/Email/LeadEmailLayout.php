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
        ])->render();
    }

    private static function colour(?string $value): ?string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', (string) $value) === 1 ? $value : null;
    }
}
