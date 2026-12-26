<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionLog;
use App\Enums\IntegrationProvider;
use App\Models\AutomationActionLog;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Services\Email\EmailSender;
use App\Services\Whatsapp\TemplateRenderer;
use App\Services\Whatsapp\WhatsappSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The communication journey, ending where a customer reads it: nothing that sends waits anywhere but for a person, it
 * goes once, and never with a raw `{{placeholder}}` in it. Providers are faked; nothing reaches a real one.
 */
class CommunicationJourneyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);

        $this->t = $this->provisionTenant('Journey Co');
        $this->asTenant($this->t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.random_int(1000, 9999)],
            'credentials' => ['access_token' => 'fake', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
        $this->lead = $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => '0551234567', 'phone' => '0551234567', 'phone_normalized' => '+966551234567', 'email' => 'n@example.test',
        ]));
        // The customer wrote first, so free text is allowed inside the window.
        $this->asTenant($this->t['tenant'], fn () => LeadMessage::create(['lead_id' => $this->lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'body' => 'مرحبا', 'status' => 'received']));
    }

    private function outbound(string $channel): int
    {
        return LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->where('channel', $channel)->count();
    }

    public function test_the_last_mile_removes_every_braced_leftover(): void
    {
        $this->assertSame('أهلًا، نتواصل معك.', TemplateRenderer::scrub('أهلًا {{name}}، نتواصل معك.'));
        $this->assertSame('مرحبا', TemplateRenderer::scrub('مرحبا {{1}}'));
        $this->assertSame('مرحبا half', TemplateRenderer::scrub('مرحبا {{ half'));
        $this->assertSame('نص عادي', TemplateRenderer::scrub('نص عادي'));
    }

    public function test_a_whatsapp_text_with_a_placeholder_leaves_without_it(): void
    {
        $this->asTenant($this->t['tenant'], fn () => app(WhatsappSender::class)->send($this->lead, 'أهلًا {{name}} و{{unknown}} تفضل', $this->t['admin']));

        $body = LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->value('body');
        $this->assertStringNotContainsString('{{', (string) $body);
        $this->assertStringContainsString('تفضل', (string) $body);
    }

    public function test_an_email_with_a_placeholder_in_subject_and_body_leaves_without_it(): void
    {
        $this->asTenant($this->t['tenant'], fn () => app(EmailSender::class)->send($this->lead, 'عرض لك {{name}}', 'تفاصيل {{project}} لدينا', $this->t['admin']));

        $m = LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->where('channel', 'email')->firstOrFail();
        $this->assertStringNotContainsString('{{', (string) $m->subject);
        $this->assertStringNotContainsString('{{', (string) $m->body);
    }

    public function test_a_send_that_waits_for_approval_sends_nothing_then_once_after_it(): void
    {
        $template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create([
            'name' => 'متابعة', 'channel' => 'whatsapp', 'body' => 'أهلًا {{name}}، معك {{agent}} من {{company}}', 'is_active' => true,
        ]));
        $log = $this->asTenant($this->t['tenant'], fn () => app(ActionLog::class)->record(
            $this->lead, null, 'lead.created', ['type' => 'send_whatsapp', 'template_uuid' => $template->uuid], AutomationActionLog::NEEDS_HUMAN, [], 'recommend',
        ));

        $this->assertSame(0, $this->outbound('whatsapp'), 'nothing leaves before a person approves');

        $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$log->uuid}/approve")->assertOk();
        $this->assertSame(1, $this->outbound('whatsapp'));
        $this->assertStringNotContainsString('{{', (string) LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->value('body'));

        $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$log->uuid}/approve")->assertStatus(422);
        $this->assertSame(1, $this->outbound('whatsapp'), 'a second press sends nothing');
    }

    public function test_another_workspace_cannot_approve_a_send_and_nothing_leaves(): void
    {
        $template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create(['name' => 'م', 'channel' => 'whatsapp', 'body' => 'أهلًا', 'is_active' => true]));
        $log = $this->asTenant($this->t['tenant'], fn () => app(ActionLog::class)->record(
            $this->lead, null, 'lead.created', ['type' => 'send_whatsapp', 'template_uuid' => $template->uuid], AutomationActionLog::NEEDS_HUMAN, [], 'recommend',
        ));

        $this->actingAs($this->provisionTenant('Other Co')['admin'])->postJson("/api/v1/automation/history/{$log->uuid}/approve")->assertNotFound();
        $this->assertSame(0, $this->outbound('whatsapp'));
    }
}
