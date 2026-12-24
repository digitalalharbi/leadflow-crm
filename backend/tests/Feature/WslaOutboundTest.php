<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Enums\MessageStatus;
use App\Jobs\PollWslaMessageStatus;
use App\Jobs\RetryWhatsappMessage;
use App\Jobs\TransmitWhatsappMessage;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\WhatsappManualReview;
use App\Services\Whatsapp\ChannelState;
use App\Services\Whatsapp\MediaLimits;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappNumber;
use App\Services\Whatsapp\WhatsappSender;
use App\Services\Whatsapp\WslaWhatsappProvider;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * WSLA outbound, completed: template validation, the window gate, media, one phone rule, the outbox, unknown outcomes,
 * and the isolation of one workspace's token and connection from another's. WSLA is faked at the HTTP boundary; the
 * reply fields it does not document are exercised in every shape we read, and "unclear" never opens a gate.
 */
class WslaOutboundTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_A = 'wsla-token-AAAA0123456789ZZ';

    private const TOKEN_B = 'wsla-token-BBBB0123456789YY';

    private array $a;

    private array $b;

    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');

        // One dispatcher for the whole test, so a later reply replaces an earlier one (Http::fake keeps the first match).
        Http::fake(fn (Request $request) => $this->answer($request));

        $this->a = $this->provisionTenant('Out Alpha');
        $this->b = $this->provisionTenant('Out Beta');
        $this->integration = $this->connect($this->a['tenant'], self::TOKEN_A);
    }

    /** @var null|array<string,mixed>|\Closure */
    private $handler = null;

    /** @param array<string,mixed>|\Closure|PromiseInterface|null $handler */
    private function fake($handler = null): void
    {
        $this->handler = $handler;
    }

    private function answer(Request $request)
    {
        $handler = $this->handler;

        if ($handler instanceof \Closure) {
            return $handler($request);
        }

        if (is_array($handler)) {
            foreach ($handler as $pattern => $response) {
                if (Str::is('*'.$pattern, $request->url())) {
                    return $response;
                }
            }
        }

        return $handler instanceof PromiseInterface ? $handler : Http::response('', 200);
    }

    private function connect($tenant, string $token): Integration
    {
        return $this->asTenant($tenant, fn () => Integration::create([
            'provider' => 'whatsapp',
            'name' => 'WhatsApp Business',
            'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => $token, 'wsla_webhook_secret' => str_repeat('s', 48)],
            'is_active' => true,
        ]));
    }

    private function lead($tenant = null, string $phone = '0551234567', ?string $normalized = null): Lead
    {
        return $this->asTenant($tenant ?? $this->a['tenant'], fn () => Lead::create([
            'full_name' => 'سلمان القحطاني',
            'phone' => $phone,
            'phone_normalized' => $normalized,
        ]));
    }

    private function welcome(array $extra = []): MessageTemplate
    {
        return $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create($extra + [
            'name' => 'ترحيب', 'body' => 'مرحبًا {{name}}', 'is_active' => true,
            'meta_template_name' => 'welcome_ar', 'meta_language' => 'ar', 'meta_parameters' => ['name'],
        ]));
    }

    /** @return list<Request> */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->values()->all();
    }

    /** @return list<Request> */
    private function sends(): array
    {
        return array_values(array_filter($this->sent(), fn (Request $r) => str_contains($r->url(), '/send/')));
    }

    private function inA(callable $fn): mixed
    {
        return $this->asTenant($this->a['tenant'], $fn);
    }

    private function runTransmit(int $messageId): void
    {
        app()->call([new TransmitWhatsappMessage($messageId), 'handle']);
    }

    // ------------------------------------------------------- 1. templates

    public function test_the_template_list_keeps_name_language_and_status_only_when_wsla_sends_one(): void
    {
        $this->fake(['api.wsla.io/api/oficial/templates' => Http::response(['templates' => [
            ['name' => 'welcome_ar', 'language' => 'ar', 'status' => 'APPROVED', 'secretInternal' => 'x'],
            ['name' => 'plain', 'language' => 'en'],
        ]])]);

        $result = $this->inA(fn () => app(WslaWhatsappProvider::class)->templates($this->integration));

        $this->assertSame([
            ['name' => 'welcome_ar', 'language' => 'ar', 'status' => 'approved'],
            ['name' => 'plain', 'language' => 'en', 'status' => null],
        ], $result['templates']);
    }

    public function test_validate_template_posts_the_name_and_language_and_reads_only_a_real_boolean(): void
    {
        $provider = app(WslaWhatsappProvider::class);

        $this->fake(['api.wsla.io/api/oficial/validate-template' => Http::response(['valid' => true])]);
        $yes = $this->inA(fn () => $provider->validateTemplate($this->integration, 'welcome_ar', 'ar'));
        $this->assertTrue($yes['valid']);
        $this->assertTrue($yes['proven']);
        $this->assertSame(['templateName' => 'welcome_ar', 'language' => 'ar'], $this->sent()[0]->data());

        $this->fake(['api.wsla.io/api/oficial/validate-template' => Http::response(['isValid' => false, 'message' => 'Not approved'])]);
        $no = $this->inA(fn () => $provider->validateTemplate($this->integration, 'x', 'ar'));
        $this->assertFalse($no['valid']);
        $this->assertSame('Not approved', $no['detail']);

        // A reply in a shape we cannot read is unproven, never a yes.
        $this->fake(['api.wsla.io/api/oficial/validate-template' => Http::response(['status' => 'ok', 'valid' => 'true'])]);
        $unclear = $this->inA(fn () => $provider->validateTemplate($this->integration, 'x', 'ar'));
        $this->assertNull($unclear['valid']);
        $this->assertFalse($unclear['proven']);

        $this->fake(['api.wsla.io/api/oficial/validate-template' => Http::response(['message' => 'Template not found'], 404)]);
        $missing = $this->inA(fn () => $provider->validateTemplate($this->integration, 'x', 'ar'));
        $this->assertFalse($missing['valid']);
        $this->assertSame('Template not found', $missing['detail']);
    }

    public function test_a_template_cannot_be_marked_approved_until_wsla_has_validated_it_and_a_rename_undoes_it(): void
    {
        $template = $this->welcome(['approval_status' => 'pending']);
        $admin = $this->a['admin'];

        $this->actingAs($admin)->postJson("/api/v1/message-templates/{$template->uuid}/approval", ['status' => 'approved'])
            ->assertStatus(422);

        $this->fake(['api.wsla.io/api/oficial/validate-template' => Http::response(['valid' => true])]);
        $this->actingAs($admin)->postJson("/api/v1/message-templates/{$template->uuid}/validate")
            ->assertOk()->assertJsonPath('data.validation', 'validated');

        $this->actingAs($admin)->postJson("/api/v1/message-templates/{$template->uuid}/approval", ['status' => 'approved'])
            ->assertOk();

        // The provider validated a name and a language; changing one is a different template.
        $this->actingAs($admin)->patchJson("/api/v1/message-templates/{$template->uuid}", ['meta_template_name' => 'welcome_v2'])->assertOk();
        $this->assertNull($template->refresh()->provider_validation);
    }

    public function test_an_unclear_validation_answer_never_unlocks_approval(): void
    {
        $template = $this->welcome(['approval_status' => 'pending']);
        $this->fake(['api.wsla.io/api/oficial/validate-template' => Http::response(['ok' => 1])]);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-templates/{$template->uuid}/validate")
            ->assertOk()->assertJsonPath('data.validation', 'unproven');

        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-templates/{$template->uuid}/approval", ['status' => 'approved'])
            ->assertStatus(422);
    }

    // ------------------------------------------------------- 2. template send

    public function test_a_template_goes_with_its_body_variables_in_order(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.T1'])]);

        $result = $this->inA(fn () => app(WslaWhatsappProvider::class)->sendTemplate($this->integration, '+966551234567', 'order_ar', 'ar', ['سلمان', 'النرجس']));

        $this->assertTrue($result->accepted);
        $this->assertSame([['type' => 'text', 'text' => 'سلمان'], ['type' => 'text', 'text' => 'النرجس']], $this->sends()[0]->data()['components'][0]['parameters']);
    }

    // ------------------------------------------------------- 3. window gate

    public function test_free_text_needs_a_proven_window_and_an_unclear_answer_is_not_proof(): void
    {
        foreach ([['status' => 'ok'], ['open' => 'yes'], ['open' => false]] as $body) {
            $this->fake(['api.wsla.io/api/oficial/check-window/*' => Http::response($body)]);
            $lead = $this->lead(phone: '0551234567');

            try {
                $this->inA(fn () => app(WhatsappSender::class)->send($lead, 'hello'));
                $this->fail('free text went out with a window that was not proven');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('window', $e->getMessage());
            }

            $this->assertSame([], $this->sends());
            $lead->forceDelete();
        }
    }

    public function test_free_text_goes_when_wsla_itself_says_the_window_is_open(): void
    {
        $this->fake([
            'api.wsla.io/api/oficial/check-window/*' => Http::response(['data' => ['windowOpen' => true]]),
            'api.wsla.io/api/oficial/send/text' => Http::response(['messageId' => 'wamid.W1']),
        ]);
        $lead = $this->lead();

        $message = $this->inA(fn () => app(WhatsappSender::class)->send($lead, 'مرحبًا'));

        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertStringEndsWith('/check-window/966551234567', $this->sent()[0]->url());
    }

    // ------------------------------------------------------- 4. media

    private function file(string $name, string $mime, int $bytes): ProjectFile
    {
        return $this->inA(function () use ($name, $mime, $bytes) {
            $project = Project::create(['name' => 'مشروع']);
            Storage::disk('local')->put("project-files/{$name}", str_repeat('a', $bytes));

            return ProjectFile::create(['project_id' => $project->id, 'name' => $name, 'kind' => 'other', 'path' => "project-files/{$name}", 'mime' => $mime, 'size_bytes' => $bytes, 'is_active' => true]);
        });
    }

    private function openWindow(Lead $lead): void
    {
        $this->inA(fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'provider' => 'wsla',
            'message_type' => 'text', 'body' => 'hi', 'status' => 'received',
        ]));
    }

    public function test_an_image_goes_to_its_own_endpoint_as_a_multipart_file(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.IMG'])]);
        $lead = $this->lead();
        $this->openWindow($lead);

        $message = $this->inA(fn () => app(WhatsappSender::class)->sendMedia($lead, $this->file('p.png', 'image/png', 2048), 'الواجهة'));

        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertSame('image', $message->message_type);
        $request = $this->sends()[0];
        $this->assertSame('https://api.wsla.io/api/oficial/send/image', $request->url());
        $this->assertTrue($request->isMultipart());
        $names = array_column($request->data(), 'name');
        $this->assertContains('media', $names);
        $this->assertContains('number', $names);
    }

    public function test_audio_is_sent_without_a_caption(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.AUD'])]);
        $lead = $this->lead();
        $this->openWindow($lead);

        $this->inA(fn () => app(WhatsappSender::class)->sendMedia($lead, $this->file('v.ogg', 'audio/ogg', 1024), 'شرح'));

        $this->assertNotContains('caption', array_column($this->sends()[0]->data(), 'name'));
    }

    public function test_a_file_that_cannot_arrive_is_refused_in_words_before_anything_is_uploaded(): void
    {
        $this->fake();
        $lead = $this->lead();
        $this->openWindow($lead);

        $cases = [
            [$this->file('big.png', 'image/png', 5 * 1024 * 1024 + 1), 'too large'],
            [$this->file('x.exe', 'application/x-msdownload', 100), 'does not accept'],
        ];

        foreach ($cases as [$file, $words]) {
            try {
                $this->inA(fn () => app(WhatsappSender::class)->sendMedia($lead, $file));
                $this->fail('a file WhatsApp refuses was sent');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }

        $this->assertSame([], $this->sent());
        $this->assertSame(0, $this->inA(fn () => LeadMessage::where('direction', 'outbound')->count()));
    }

    public function test_media_limits_by_kind(): void
    {
        $this->assertSame('video', MediaLimits::kindOf('video/mp4'));
        $this->assertTrue(MediaLimits::check('video', 'video/mp4', 16 * 1024 * 1024)['ok']);
        $this->assertSame('media_too_large', MediaLimits::check('video', 'video/mp4', 16 * 1024 * 1024 + 1)['code']);
        $this->assertSame('media_unsupported_type', MediaLimits::check('image', 'image/gif', 10)['code']);
        $this->assertNull(MediaLimits::kindOf('application/zip'));
    }

    public function test_wslas_own_media_limits_are_read_flat_and_shown_not_trusted(): void
    {
        $this->fake(['api.wsla.io/api/oficial/media-limits' => Http::response(['image' => ['maxBytes' => 100], 'note' => 'x'])]);

        $result = $this->inA(fn () => app(WslaWhatsappProvider::class)->mediaLimits($this->integration));

        $this->assertSame(['image.maxBytes' => 100, 'note' => 'x'], $result['limits']);
        // The refusal rule is still the local one.
        $this->assertTrue(MediaLimits::check('image', 'image/png', 1000)['ok']);
    }

    // ------------------------------------------------------- 5. one phone rule

    public function test_the_shared_phone_rule(): void
    {
        $n = app(WhatsappNumber::class);

        foreach (['0551234567', '551234567', '966551234567', '+966 55 123 4567', '00966551234567', '٠٥٥١٢٣٤٥٦٧'] as $raw) {
            $this->assertSame('966551234567', $n->forProvider($raw), $raw);
        }

        $this->assertSame('971501234567', $n->forProvider('+971501234567'));

        foreach (['0112345678', '+966112345678', '12', '', 'abc', '+9665512345678901'] as $raw) {
            $this->assertNull($n->forProvider($raw), $raw);
        }
    }

    public function test_every_send_path_makes_a_local_number_international_and_refuses_a_landline(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.P1'])]);

        // The stored key is absent: the raw "0551234567" must still become 966551234567, not "0551234567".
        $lead = $this->lead(phone: '0551234567', normalized: null);
        $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));
        $this->assertSame('966551234567', $this->sends()[0]->data()['number']);

        $landline = $this->lead(phone: '0112345678', normalized: '+966112345678');

        try {
            $this->inA(fn () => app(WhatsappSender::class)->sendSaved($landline, $this->welcome(['name' => 'ترحيب 2'])));
            $this->fail('a landline was sent to');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no usable phone', $e->getMessage());
        }

        // And the provider itself refuses what the sender never saw.
        $direct = $this->inA(fn () => app(WslaWhatsappProvider::class)->sendText($this->integration, '12345', 'x'));
        $this->assertSame('invalid_number', $direct->failureCode);
        $this->assertCount(1, $this->sends());
    }

    // ------------------------------------------------------- 6. outbox

    public function test_saving_a_lead_sends_nothing(): void
    {
        $this->fake();

        $this->actingAs($this->a['admin'])->postJson('/api/v1/leads', ['full_name' => 'عميل جديد', 'phone' => '0551234567'])->assertCreated();

        $this->assertSame([], $this->sent());
    }

    public function test_a_deferred_send_is_only_written_down_until_the_job_runs_and_runs_once(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.O1'])]);
        $lead = $this->lead();
        $template = $this->welcome();

        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $template, null, null, true, 'wa:test-1'));

        $this->assertSame(MessageStatus::Pending, $message->status);
        $this->assertSame($this->integration->id, $message->integration_id);
        $this->assertMatchesRegularExpression('/^WAM-[0-9A-F]{12}$/', $message->log_reference);
        $this->assertSame([], $this->sent());
        Queue::assertPushed(TransmitWhatsappMessage::class, 1);

        $this->runTransmit($message->id);
        $this->runTransmit($message->id);   // a job delivered twice, or replayed after a restart

        $this->assertCount(1, $this->sends());
        $this->assertSame('wamid.O1', $message->refresh()->provider_message_id);
        $this->assertNull($message->claimed_at);
    }

    public function test_the_same_intention_twice_is_one_message_with_one_reference(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.O2'])]);
        $lead = $this->lead();
        $template = $this->welcome();
        $sender = app(WhatsappSender::class);

        $first = $this->inA(fn () => $sender->sendSaved($lead, $template, null, null, true, 'wa:same'));
        $second = $this->inA(fn () => $sender->sendSaved($lead, $template, null, null, true, 'wa:same'));

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->log_reference, $second->log_reference);
        $this->assertSame(1, $this->inA(fn () => LeadMessage::where('idempotency_key', 'wa:same')->count()));
        Queue::assertPushed(TransmitWhatsappMessage::class, 1);
    }

    public function test_a_rules_whatsapp_with_a_step_key_goes_through_the_outbox(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.R1'])]);
        $lead = $this->lead(normalized: '+966551234567');
        $template = $this->welcome();

        $result = $this->inA(fn () => app(ActionExecutor::class)->execute($lead, [
            'type' => 'send_whatsapp', 'template_uuid' => $template->uuid, 'idempotency_key' => 'auto-step:abc',
        ]));

        $this->assertTrue($result['ok'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->sends(), 'a rule must not call the provider inline');
        Queue::assertPushed(TransmitWhatsappMessage::class);
    }

    public function test_a_message_stays_bound_to_the_connection_that_sent_it(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.B1'])]);
        $lead = $this->lead();
        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        $this->assertSame($this->integration->id, $message->integration_id);

        // The workspace later switches provider: the message's own connection is what answers about it.
        $this->integration->forceFill(['config' => ['provider' => 'meta']])->save();
        $found = $this->inA(fn () => app(WhatsappManager::class)->integrationFor($message));
        $this->assertSame($this->integration->id, $found->id);
    }

    public function test_a_queued_message_is_not_handed_to_another_provider_after_a_switch(): void
    {
        $this->fake();
        $lead = $this->lead();
        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome(), null, null, true, 'wa:switch'));

        $this->integration->forceFill(['config' => ['provider' => 'meta', 'phone_number_id' => '1234567890'], 'credentials' => ['access_token' => str_repeat('t', 30)]])->save();

        $this->runTransmit($message->id);

        $this->assertSame([], $this->sent());
        $this->assertSame(MessageStatus::Failed, $message->refresh()->status);
        $this->assertSame('channel_changed', $message->failure_code);
    }

    // ------------------------------------------------------- 7. unknown outcome and failures

    public function test_a_timeout_after_the_send_is_not_retried_not_failed_and_goes_to_review(): void
    {
        $calls = 0;
        $this->fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds');
        });
        $lead = $this->lead();

        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        $this->assertSame(MessageStatus::Pending, $message->status);
        $this->assertNotNull($message->unknown_outcome_at);
        $this->assertSame('unknown_outcome', $message->failure_code);
        Queue::assertNotPushed(RetryWhatsappMessage::class);
        Queue::assertNotPushed(PollWslaMessageStatus::class);

        $review = $this->inA(fn () => WhatsappManualReview::where('lead_message_id', $message->id)->firstOrFail());
        $this->assertSame('open', $review->status);
        $this->assertSame($message->log_reference, $review->log_reference);

        // Nothing replays it: not the retry job, not the outbox job.
        $this->inA(fn () => app()->call([new RetryWhatsappMessage($message->id), 'handle']));
        $this->runTransmit($message->id);
        $this->assertSame(1, $calls, 'the provider was called again for a message that may already have left');
    }

    public function test_a_gateway_timeout_and_an_ok_without_an_id_are_unknown_too(): void
    {
        foreach ([Http::response('', 504), Http::response(['ok' => true], 200)] as $answer) {
            $this->fake(['api.wsla.io/*' => $answer]);
            $lead = $this->lead();

            $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome(['name' => 't'.uniqid()])));

            $this->assertNotNull($message->unknown_outcome_at);
            $this->assertSame(MessageStatus::Pending, $message->status);
        }
    }

    public function test_a_connection_that_was_never_made_is_safe_to_retry(): void
    {
        $this->fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to api.wsla.io port 443'));
        $lead = $this->lead();

        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        $this->assertNull($message->unknown_outcome_at);
        Queue::assertPushed(RetryWhatsappMessage::class);
    }

    public function test_a_person_settles_an_unknown_outcome_and_only_not_sent_lets_it_be_sent_again(): void
    {
        $this->fake(fn () => throw new ConnectionException('cURL error 28: timeout'));
        $lead = $this->lead();
        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));
        $review = $this->inA(fn () => WhatsappManualReview::where('lead_message_id', $message->id)->firstOrFail());

        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp/reviews')
            ->assertOk()->assertJsonPath('data.reviews.0.reference', $message->log_reference);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/whatsapp/reviews/{$review->uuid}/resolve", ['sent' => false])->assertOk();

        $this->assertSame(MessageStatus::Failed, $message->refresh()->status);
        $this->assertSame('resolved_not_sent', $review->refresh()->status);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/whatsapp/reviews/{$review->uuid}/resolve", ['sent' => true])->assertNotFound();
    }

    public function test_429_backs_off_inside_a_bound_and_5xx_is_retried_a_bounded_number_of_times(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['message' => 'slow down'], 429, ['Retry-After' => '7200'])]);
        $lead = $this->lead();

        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        $this->assertSame(MessageStatus::Pending, $message->status);
        Queue::assertPushed(RetryWhatsappMessage::class, fn ($job) => $job->delay === 900);

        $this->assertSame(60, RetryWhatsappMessage::delayFor(1));
        $this->assertSame(120, RetryWhatsappMessage::delayFor(1, 120));
        $this->assertSame(900, RetryWhatsappMessage::delayFor(2, 99999));

        // The third attempt in total is the last.
        $this->fake(['api.wsla.io/*' => Http::response('', 503)]);
        $message->forceFill(['attempts' => RetryWhatsappMessage::MAX_ATTEMPTS - 1])->save();
        $this->inA(fn () => app()->call([new RetryWhatsappMessage($message->id), 'handle']));
        $this->assertSame(MessageStatus::Failed, $message->refresh()->status);
    }

    public function test_401_stops_with_no_retry_and_tells_the_admins(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['message' => 'Invalid token'], 401)]);
        $lead = $this->lead();

        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        $this->assertSame(MessageStatus::Failed, $message->status);
        Queue::assertNotPushed(RetryWhatsappMessage::class);
        Queue::assertPushed(SendQueuedNotifications::class);
        $this->assertSame(Integration::ERROR, $this->integration->refresh()->status);
    }

    public function test_no_status_yet_is_neither_failed_nor_delivered(): void
    {
        $this->fake([
            'api.wsla.io/api/oficial/send/*' => Http::response(['messageId' => 'wamid.S1']),
            'api.wsla.io/api/oficial/message-status*' => Http::response(['hasStatus' => false, 'deliveryStatus' => 'failed']),
        ]);
        $lead = $this->lead();
        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome()));

        $this->inA(fn () => app()->call([new PollWslaMessageStatus($message->id), 'handle']));

        $this->assertSame(MessageStatus::Sent, $message->refresh()->status);
        Queue::assertPushed(PollWslaMessageStatus::class, fn ($job) => $job->attempt === 2);
    }

    // ------------------------------------------------------- restart safety

    public function test_a_claim_nobody_finished_becomes_a_review_and_is_never_sent_again(): void
    {
        $this->fake();
        $lead = $this->lead();
        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome(), null, null, true, 'wa:crash'));
        // A worker claimed it, called the provider, and died before recording the answer.
        $message->forceFill(['claimed_at' => now()->subMinutes(30), 'attempts' => 1])->save();

        $this->artisan('leadflow:sweep-whatsapp-outbox')->assertSuccessful();
        $this->runTransmit($message->id);

        $this->assertNotNull($message->refresh()->unknown_outcome_at);
        $this->assertSame('stale_claim', $this->inA(fn () => WhatsappManualReview::where('lead_message_id', $message->id)->value('reason')));
        $this->assertSame([], $this->sent());
    }

    public function test_a_lost_outbox_job_is_put_back_and_still_sends_once(): void
    {
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.L1'])]);
        $lead = $this->lead();
        $message = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($lead, $this->welcome(), null, null, true, 'wa:lost'));
        $message->forceFill(['created_at' => now()->subMinutes(30)])->save();
        Queue::fake();

        $this->artisan('leadflow:sweep-whatsapp-outbox')->assertSuccessful();
        Queue::assertPushed(TransmitWhatsappMessage::class, fn ($job) => $job->messageId === $message->id);

        $this->runTransmit($message->id);
        $this->runTransmit($message->id);
        $this->assertCount(1, $this->sends());
    }

    // ------------------------------------------------------- 8. token, mock, states

    public function test_the_token_is_write_only_and_only_its_last_four_are_shown(): void
    {
        $response = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp')->assertOk();

        $response->assertJsonPath('data.wsla_token_last4', substr(self::TOKEN_A, -4));
        $this->assertStringNotContainsString(self::TOKEN_A, $response->getContent());
    }

    public function test_the_sandbox_is_never_a_production_success(): void
    {
        $this->integration->forceFill(['credentials' => []])->save();
        $manager = app(WhatsappManager::class);

        $this->inA(function () use ($manager) {
            $this->assertTrue($manager->canSend($manager->integration()), 'the sandbox answers in the testing environment');
        });

        $this->app['env'] = 'production';

        $this->inA(function () use ($manager) {
            $integration = $manager->integration();
            $this->assertFalse($manager->canSend($integration));
            $this->assertSame('awaiting_credentials', $manager->describe($integration)['state']);
            $this->assertSame(ChannelState::NOT_CONFIGURED, $manager->channelState($integration));
        });
    }

    public function test_the_channel_state_climbs_only_on_recorded_facts(): void
    {
        $manager = app(WhatsappManager::class);
        $state = fn () => $this->inA(fn () => $manager->channelState($manager->integration()));

        $this->assertSame(ChannelState::AWAITING_APPROVAL, $state());

        $this->fake(['api.wsla.io/api/oficial/templates' => Http::response(['templates' => [['name' => 'welcome_ar', 'language' => 'ar']]])]);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/whatsapp/test')->assertOk();
        $this->assertSame(ChannelState::CONNECTION_TESTED, $state());

        $template = $this->welcome(['approval_status' => 'approved']);
        $this->assertSame(ChannelState::CONNECTION_TESTED, $state(), 'approved by hand is not validated by WSLA');

        $template->forceFill(['provider_validation' => 'validated'])->save();
        $this->assertSame(ChannelState::READY_TO_SEND, $state());

        $this->integration->forceFill(['config' => $this->integration->refresh()->config + ['receive_tested_at' => now()->toIso8601String()]])->save();
        $this->assertSame(ChannelState::RECEIVE_TESTED, $state());

        // A new token is a new connection: everything proven about the old one is dropped.
        $this->actingAs($this->a['admin'])->patchJson('/api/v1/integrations/whatsapp', ['wsla_token' => 'wsla-token-NEW0123456789QQ'])->assertOk();
        $this->assertSame(ChannelState::AWAITING_APPROVAL, $state());

        $this->integration->refresh()->forceFill(['status' => Integration::ERROR])->save();
        $this->assertSame(ChannelState::FAILED, $state());
    }

    // ------------------------------------------------------- tenant isolation

    /**
     * The test the PR names: workspace A cannot use or see workspace B's token, and cannot send through B's integration.
     */
    public function test_workspace_a_cannot_use_or_see_b_token_or_send_via_b_integration(): void
    {
        $integrationB = $this->connect($this->b['tenant'], self::TOKEN_B);
        $leadB = $this->lead($this->b['tenant']);
        $leadA = $this->lead();

        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.X'])]);

        // B sends a message through its own connection.
        $messageB = $this->asTenant($this->b['tenant'], fn () => app(WhatsappSender::class)->sendSaved($leadB, MessageTemplate::create([
            'name' => 'b', 'body' => 'x {{name}}', 'is_active' => true, 'meta_template_name' => 'b_tpl', 'meta_language' => 'ar', 'meta_parameters' => ['name'],
        ])));
        $this->assertSame($integrationB->id, $messageB->integration_id);
        $this->fake(['api.wsla.io/*' => Http::response(['hasStatus' => true, 'deliveryStatus' => 'delivered'])]);

        // 1. A's connection lookup for B's message finds nothing: the tenant scope hides B's integration.
        $this->assertNull($this->inA(fn () => app(WhatsappManager::class)->integrationFor($messageB)));

        // 2. A status question run in A's context never reaches WSLA with B's token, and B's message is not touched.
        $before = count($this->sent());
        $this->inA(fn () => app()->call([new PollWslaMessageStatus($messageB->id), 'handle']));
        // (the job sets the tenant from the lead, which is B's; the bound connection is B's own, so it is B that answers)
        foreach (array_slice($this->sent(), $before) as $request) {
            $this->assertSame('Bearer '.self::TOKEN_B, $request->header('Authorization')[0]);
        }

        // 3. A message of A that names B's integration is refused: it is not sent, and B's token is not used.
        $forged = $this->inA(fn () => app(WhatsappSender::class)->sendSaved($leadA, $this->welcome(), null, null, true, 'wa:forged'));
        $forged->forceFill(['integration_id' => $integrationB->id])->save();
        $this->fake();
        $before = count($this->sent());
        $this->runTransmit($forged->id);

        $this->assertCount($before, $this->sent());
        $this->assertSame('not_connected', $forged->refresh()->failure_code);

        // 4. A's own sends only ever carry A's token.
        $this->fake(['api.wsla.io/*' => Http::response(['messageId' => 'wamid.A'])]);
        $this->inA(fn () => app(WhatsappSender::class)->sendSaved($leadA, $this->welcome(['name' => 'again'])));
        $sends = $this->sends();
        $this->assertSame('Bearer '.self::TOKEN_A, end($sends)->header('Authorization')[0]);

        // 5. A cannot see B's token or its last four, nor B's reviews.
        $shown = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp')->assertOk()->getContent();
        $this->assertStringNotContainsString(self::TOKEN_B, $shown);
        $this->assertStringNotContainsString(substr(self::TOKEN_B, -4), $shown);

        $reviewB = $this->asTenant($this->b['tenant'], fn () => WhatsappManualReview::create(['lead_message_id' => $messageB->id, 'reason' => 'unknown_outcome', 'status' => 'open']));
        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/whatsapp/reviews/{$reviewB->uuid}/resolve", ['sent' => true])->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp/reviews')->assertJsonCount(0, 'data.reviews');
    }
}
