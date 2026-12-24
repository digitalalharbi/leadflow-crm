<?php

namespace Tests\Feature;

use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\PollWslaMessageStatus;
use App\Jobs\RetryWhatsappMessage;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\WhatsappEvent;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappSender;
use App\Services\Whatsapp\WslaWhatsappProvider;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * WhatsApp through WSLA's official API, with WSLA faked at the HTTP boundary.
 *
 * They prove the requests are the ones WSLA documents and that a workspace's
 * token, address and captured deliveries stay its own. They do not prove WSLA
 * accepts them — only the live test in docs/WSLA.md does, and the integration
 * is not reported as verified until it has been run.
 */
class WslaWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'wsla-token-0123456789ABCDEF';

    private const SECRET = 'S3cretS3cretS3cretS3cretS3cretS3cretS3cret12';

    private array $a;

    private array $b;

    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->a = $this->provisionTenant('Wsla Alpha');
        $this->b = $this->provisionTenant('Wsla Beta');
        $this->integration = $this->connect($this->a['tenant'], self::TOKEN, self::SECRET);
    }

    private function connect($tenant, string $token, string $secret): Integration
    {
        return $this->asTenant($tenant, fn () => Integration::create([
            'provider' => 'whatsapp',
            'name' => 'WhatsApp Business',
            'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => $token, 'wsla_webhook_secret' => $secret],
            'is_active' => true,
        ]));
    }

    private function lead($tenant = null, string $phone = '+966551234567'): Lead
    {
        return $this->asTenant($tenant ?? $this->a['tenant'], fn () => Lead::create([
            'full_name' => 'سلمان القحطاني',
            'phone' => '0551234567',
            'phone_normalized' => $phone,
        ]));
    }

    private function welcome(): MessageTemplate
    {
        return $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create([
            'name' => 'ترحيب',
            'body' => 'مرحبًا {{name}}',
            'is_active' => true,
            'meta_template_name' => 'welcome_ar',
            'meta_language' => 'ar',
            'meta_parameters' => ['name'],
        ]));
    }

    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->all();
    }

    // ------------------------------------------------------------ routing

    public function test_a_wsla_workspace_is_live_with_only_a_token_and_uses_the_wsla_provider(): void
    {
        $manager = app(WhatsappManager::class);

        $this->asTenant($this->a['tenant'], function () use ($manager) {
            $integration = $manager->integration();

            $this->assertTrue($manager->isLive($integration));
            $this->assertSame('wsla', $manager->providerFor($integration)->key());
        });
    }

    public function test_a_workspace_without_a_token_is_not_live_and_never_reaches_wsla(): void
    {
        $this->integration->forceFill(['credentials' => ['wsla_webhook_secret' => self::SECRET]])->save();
        Http::fake();

        $manager = app(WhatsappManager::class);

        $this->asTenant($this->a['tenant'], function () use ($manager) {
            $this->assertFalse($manager->isLive($manager->integration()));
        });

        $this->assertSame([], $this->sent());
    }

    // ------------------------------------------------------------ sending

    public function test_the_welcome_template_goes_to_the_documented_endpoint_with_the_documented_body(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.WSLA1'])]);
        $lead = $this->lead();

        $message = $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)
            ->sendSaved($lead, $this->welcome()));

        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertSame('wsla', $message->provider);
        $this->assertSame('wamid.WSLA1', $message->provider_message_id);

        $request = $this->sent()[0];

        $this->assertSame('https://api.wsla.io/api/oficial/send/template', $request->url());
        $this->assertSame('Bearer '.self::TOKEN, $request->header('Authorization')[0]);
        $this->assertEquals([
            'number' => '966551234567',            // no plus, no spaces
            'templateName' => 'welcome_ar',
            'language' => 'ar',
            'components' => [[
                'type' => 'body',
                'parameters' => [['type' => 'text', 'text' => 'سلمان']],
            ]],
        ], $request->data());
    }

    public function test_an_accepted_send_starts_following_delivery(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.WSLA2'])]);
        $lead = $this->lead();

        $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        Queue::assertPushed(PollWslaMessageStatus::class, fn ($job) => $job->attempt === 1);
    }

    public function test_free_text_to_a_cold_lead_is_refused_before_wsla_is_called(): void
    {
        Http::fake();
        $lead = $this->lead();

        $this->expectException(RuntimeException::class);

        try {
            $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)->send($lead, 'hello'));
        } finally {
            // The window was asked about (a GET that sends nothing); no message was sent.
            $this->assertSame([], array_values(array_filter($this->sent(), fn ($r) => str_contains($r->url(), '/send/'))));
        }
    }

    public function test_a_refused_token_fails_without_retry_and_marks_the_integration(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['message' => 'Invalid token'], 401)]);
        $lead = $this->lead();

        $message = $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)
            ->sendSaved($lead, $this->welcome()));

        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertSame('401', $message->failure_code);
        $this->assertSame(Integration::ERROR, $this->integration->refresh()->status);
        // No retry; the only job is the admin's notification.
        Queue::assertNotPushed(RetryWhatsappMessage::class);
        Queue::assertNotPushed(PollWslaMessageStatus::class);
    }

    public function test_a_wsla_outage_is_retried_not_failed(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response('', 503)]);
        $lead = $this->lead();

        $message = $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)
            ->sendSaved($lead, $this->welcome()));

        $this->assertSame(MessageStatus::Pending, $message->status);
        Queue::assertPushed(RetryWhatsappMessage::class);
    }

    // ----------------------------------------------------- delivery truth

    private function sentMessage(): LeadMessage
    {
        $lead = $this->lead();

        return $this->asTenant($this->a['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id,
            'direction' => MessageDirection::Outbound,
            'channel' => MessageChannel::Whatsapp,
            'provider' => 'wsla',
            'provider_message_id' => 'wamid.POLL1',
            'message_type' => 'template',
            'body' => 'مرحبًا',
            'status' => MessageStatus::Sent,
        ]));
    }

    private function poll(LeadMessage $message, int $attempt = 1): void
    {
        (new PollWslaMessageStatus($message->id, $attempt))
            ->handle(app(WhatsappManager::class), app(WslaWhatsappProvider::class), app(TenantContext::class));
    }

    public function test_delivered_advances_the_message_and_keeps_watching_for_read(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['hasStatus' => true, 'deliveryStatus' => 'delivered'])]);
        $message = $this->sentMessage();

        $this->poll($message);

        $this->assertSame(MessageStatus::Delivered, $message->refresh()->status);
        Queue::assertPushed(PollWslaMessageStatus::class, fn ($j) => $j->attempt === 2);

        $this->assertStringContainsString('message-status?wamid=wamid.POLL1', $this->sent()[0]->url());
    }

    public function test_read_is_final(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['hasStatus' => true, 'deliveryStatus' => 'read'])]);
        $message = $this->sentMessage();

        $this->poll($message);

        $this->assertSame(MessageStatus::Read, $message->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_a_failure_keeps_metas_reason_for_the_team(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response([
            'hasStatus' => true,
            'deliveryStatus' => 'failed',
            'errorCode' => '131026',
            'failureReason' => 'Message undeliverable',
        ])]);
        $message = $this->sentMessage();

        $this->poll($message);

        $message->refresh();
        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertSame('131026', $message->failure_code);
        $this->assertSame('Message undeliverable', $message->failure_reason);
    }

    public function test_no_status_yet_means_ask_again_not_failed(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['hasStatus' => false])]);
        $message = $this->sentMessage();

        $this->poll($message);

        $this->assertSame(MessageStatus::Sent, $message->refresh()->status);
        Queue::assertPushed(PollWslaMessageStatus::class, fn ($j) => $j->attempt === 2);
    }

    public function test_the_schedule_ends(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response(['hasStatus' => false])]);
        $message = $this->sentMessage();

        $this->poll($message, count(PollWslaMessageStatus::SCHEDULE));

        Queue::assertNothingPushed();
    }

    // ------------------------------------------------------------ webhook

    private function deliver(string $uuid, string $secret, array $body = ['x' => 1])
    {
        return $this->postJson("/api/v1/integrations/wsla/webhook/{$uuid}/{$secret}", $body);
    }

    public function test_the_right_address_keeps_a_scrubbed_sample_of_the_delivery(): void
    {
        $this->deliver($this->integration->uuid, self::SECRET, ['anything' => ['nested' => 'مرحبا', 'type' => 'text']])
            ->assertOk();

        $event = $this->asTenant($this->a['tenant'], fn () => WhatsappEvent::query()
            ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->firstOrFail());

        // The shape survives; the words do not. (The full proof is WslaCaptureHardeningTest.)
        $this->assertEquals(['anything' => ['nested' => '[text:5]', 'type' => 'text']], $event->payload);
        $this->assertSame('quarantined', $event->outcome);
        $this->assertSame($this->a['tenant']->id, $event->tenant_id);
    }

    public function test_a_wrong_secret_and_an_unknown_workspace_answer_the_same_and_store_nothing(): void
    {
        $wrongSecret = $this->deliver($this->integration->uuid, str_repeat('Z', 44));
        $unknown = $this->deliver('00000000-0000-4000-8000-000000000000', self::SECRET);

        $wrongSecret->assertNotFound();
        $unknown->assertNotFound();
        $this->assertSame($wrongSecret->getContent(), $unknown->getContent());

        $this->assertSame(0, WhatsappEvent::withoutGlobalScopes()
            ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->count());
    }

    public function test_one_workspaces_secret_does_not_open_another_workspaces_address(): void
    {
        $other = $this->connect($this->b['tenant'], 'wsla-token-BBBBBBBBBBBBBBBB', 'B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3');

        // Alpha's secret on Beta's address.
        $this->deliver($other->uuid, self::SECRET)->assertNotFound();

        $this->assertSame(0, WhatsappEvent::withoutGlobalScopes()
            ->where('tenant_id', $this->b['tenant']->id)
            ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->count());
    }

    public function test_only_the_newest_deliveries_are_kept(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->deliver($this->integration->uuid, self::SECRET, ['n' => $i])->assertOk();
        }

        $rows = WhatsappEvent::withoutGlobalScopes()
            ->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->orderBy('id')->get();

        $this->assertCount((int) config('retention.wsla_capture_max'), $rows);
        $this->assertSame(54, $rows->last()->payload['n']);
    }

    // ----------------------------------------------- settings and isolation

    public function test_the_token_is_written_encrypted_and_never_returned(): void
    {
        $response = $this->actingAs($this->b['admin'])->patchJson('/api/v1/integrations/whatsapp', [
            'provider' => 'wsla',
            'wsla_token' => 'secret-token-BBBBBBBBBBBBBBBBBBBB',
        ])->assertOk()
            ->assertJsonPath('data.provider', 'wsla')
            ->assertJsonPath('data.has_wsla_token', true)
            ->assertJsonPath('data.wsla_token_last4', 'BBBB')
            ->assertJsonPath('data.mode', 'live');

        $this->assertStringNotContainsString('secret-token-BBBB', $response->getContent());
        $this->assertStringNotContainsString('wsla_webhook_secret', $response->getContent());

        $raw = \DB::table('integrations')->where('tenant_id', $this->b['tenant']->id)->value('credentials');
        $this->assertStringNotContainsString('secret-token-BBBB', (string) $raw);
    }

    public function test_the_connection_test_lists_templates_and_messages_nobody(): void
    {
        Http::fake(['api.wsla.io/*' => Http::response([
            'templates' => [['name' => 'welcome_ar', 'language' => 'ar'], ['name' => 'followup_ar', 'language' => 'ar']],
        ])]);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/whatsapp/test')
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.templates.0.name', 'welcome_ar');

        $this->assertCount(1, $this->sent());
        $this->assertStringEndsWith('/api/oficial/templates', $this->sent()[0]->url());
    }

    public function test_a_workspace_never_reads_captures_not_even_its_own(): void
    {
        $this->deliver($this->integration->uuid, self::SECRET, ['mine' => 'alpha'])->assertOk();

        // The tenant-side reader is gone: a sample is the provider's wire format, for the platform owner only.
        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp/wsla-captures')->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/super-admin/wsla/captures')->assertNotFound();
    }

    public function test_rotating_the_address_kills_the_old_one(): void
    {
        $url = $this->actingAs($this->a['admin'])
            ->postJson('/api/v1/integrations/whatsapp/rotate-wsla-webhook')
            ->assertOk()->json('data.webhook_url');

        $this->assertStringContainsString($this->integration->uuid, $url);

        $this->deliver($this->integration->uuid, self::SECRET)->assertNotFound();

        $path = parse_url($url, PHP_URL_PATH);
        $this->postJson($path, ['x' => 1])->assertOk();
    }
}
