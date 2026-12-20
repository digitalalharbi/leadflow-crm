<?php

namespace App\Services\Email;

use App\Domain\Mail\OutboundEmail;
use App\Models\Lead;
use App\Models\User;
use App\Services\Whatsapp\TemplateRenderer;
use App\Support\TenantContext;
use Illuminate\Support\Str;

/**
 * An email that is being written: shown, or sent to its own author, never to a customer.
 */
class LeadEmailDraft
{
    private const SAMPLE = [
        'name' => 'خالد', 'agent' => 'نواف', 'project' => 'أبراج النخيل', 'city' => 'الرياض', 'price' => '850,000',
        'facts' => "الموقع: شمال الرياض\nيبدأ السعر من 850,000 ريال", 'questions' => '1. ما ميزانيتك التقريبية؟', 'link' => null,
        'appointment_time' => '2026/12/24 الساعة 5:00 مساءً',
    ];

    public function __construct(
        private TemplateRenderer $renderer,
        private LeadEmailLayout $layout,
        private EmailManager $manager,
    ) {}

    /**
     * @param  array<string,mixed>  $draft
     * @return array{subject:string, html:string, text:string}
     */
    public function render(array $draft, ?Lead $lead, User $actor): array
    {
        $tenant = app(TenantContext::class)->get() ?? $actor->tenant;
        $company = (string) ($tenant?->branding?->company_name ?: $tenant?->name);
        $fill = fn (string $text): string => $lead !== null
            ? $this->renderer->render($text, $lead, $actor)
            : $this->sample($text, $company);

        $design = (array) ($draft['design'] ?? []);

        $design = LeadEmailLayout::filled($design, $fill);

        $body = $fill((string) $draft['body']);
        $html = $this->layout->render(
            '<div dir="auto">'.nl2br(e($body), false).'</div>',
            $design,
            $tenant,
            $company,
            $design['button_url'] ?? null,
        );

        return ['subject' => $fill((string) $draft['subject']), 'html' => $html, 'text' => $body];
    }

    /** A WhatsApp message as the customer will read it: the lead's own facts when one is named, sample ones otherwise. */
    public function renderText(string $body, ?Lead $lead, User $actor): string
    {
        $tenant = app(TenantContext::class)->get() ?? $actor->tenant;
        $company = (string) ($tenant?->branding?->company_name ?: $tenant?->name);

        return $lead !== null ? $this->renderer->render($body, $lead, $actor) : $this->sample($body, $company);
    }

    /**
     * @param  array<string,mixed>  $draft
     * @return string|null why it was not sent
     */
    public function sendTest(array $draft, User $actor): ?string
    {
        if (blank($actor->email)) {
            return 'Your account has no email address.';
        }

        $rendered = $this->render($draft, null, $actor);
        $integration = $this->manager->integration();
        $tenant = app(TenantContext::class)->get() ?? $actor->tenant;
        $from = $this->manager->from($integration, $tenant?->branding?->company_name ?: $tenant?->name);

        $result = $this->manager->door($integration)->send(new OutboundEmail(
            $actor->email, $actor->name, '[تجربة] '.$rendered['subject'], $rendered['html'], $rendered['text'],
            $from['address'], $from['name'], Str::uuid()->toString(), ['kind' => 'template_test'],
        ));

        return $result->ok ? null : Str::limit((string) $result->error, 200);
    }

    private function sample(string $text, string $company): string
    {
        $values = self::SAMPLE + ['company' => $company ?: 'شركتك'];

        $filled = (string) preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*(?:\|([^{}]*))?\}\}/iu',
            fn (array $m) => (string) (($values[strtolower($m[1])] ?? null) ?: trim($m[2] ?? '')),
            $text,
        );

        // The same last sweep the real renderer makes: nothing braced reaches a preview either.
        return trim((string) preg_replace('/\{\{[^}\n]*\}\}?|\{\{/u', '', $filled));
    }
}
