<?php

namespace Tests\Feature;

use App\Console\Commands\PurgeWslaCaptures;
use App\Models\AuditLog;
use App\Models\Integration;
use App\Models\WhatsappEvent;
use App\Services\Whatsapp\Wsla\SampleScrubber;
use App\Support\SecretAddressScrubber;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sentry\Event;
use Tests\TestCase;

/**
 * What WSLA's webhook sent is kept as a SCRUBBED, short-lived sample that only the platform owner reads, and the secret in the
 * webhook address never reaches storage, a log format or an error report.
 *
 * Tenant isolation: `test_a_workspace_never_reads_a_capture_not_even_its_own` and the rotation test (one workspace's rotation
 * touches only its own captures).
 */
class WslaCaptureHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'S3cretS3cretS3cretS3cretS3cretS3cretS3cret12';

    private array $a;

    private array $b;

    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->provisionTenant('Hard Alpha');
        $this->b = $this->provisionTenant('Hard Beta');
        $this->integration = $this->connect($this->a['tenant'], self::SECRET);
    }

    private function connect($tenant, string $secret): Integration
    {
        return $this->asTenant($tenant, fn () => Integration::create([
            'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => 'wsla-token-0123456789ABCDEF', 'wsla_webhook_secret' => $secret],
            'is_active' => true,
        ]));
    }

    private function deliver(array $body, array $headers = [], ?Integration $integration = null, string $secret = self::SECRET)
    {
        return $this->withHeaders($headers)->postJson('/api/v1/integrations/wsla/webhook/'.($integration ?? $this->integration)->uuid."/{$secret}", $body);
    }

    private function stored(): string
    {
        return WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->get()
            ->map(fn (WhatsappEvent $e) => json_encode(['payload' => $e->payload, 'detail' => $e->detail, 'id' => $e->event_id, 'phone' => $e->from_phone], JSON_UNESCAPED_UNICODE))->implode("\n");
    }

    // ------------------------------------------------ nothing personal is stored

    public function test_no_pii_token_or_address_part_is_stored_in_a_sample(): void
    {
        $this->deliver([
            'event' => 'message', 'type' => 'text', 'status' => 'delivered',
            'data' => [
                'messageId' => 'wamid.HBgLOTY2NTUxMjM0NTY3FQIAEhgg',
                'from' => '966551234567', 'to' => '+966 50 123 4567', 'wa_id' => 966551234567,
                'name' => 'سلمان القحطاني', 'email' => 'salman@example.com',
                'text' => ['body' => 'رقمي ٠٥٥١٢٣٤٥٦٧ وأبغى الفيلا'],
                'timestamp' => 1766600000,
                'access_token' => 'EAAGm0PX4ZCpsBAKZB5SECRETTOKEN', 'webhook' => 'https://mohtam.pro/api/v1/integrations/wsla/webhook/'.$this->integration->uuid.'/'.self::SECRET,
                'media' => ['url' => 'https://cdn.example.com/f/abc?token=ZZZ', 'mime_type' => 'image/jpeg'],
                'phone_numbers' => ['966551234567' => 'x'],
            ],
        ], ['Authorization' => 'Bearer top-secret-bearer', 'X-Custom-Token' => 'custom-secret-value'])->assertOk();

        $stored = $this->stored();

        foreach (['966551234567', '50 123 4567', 'سلمان', 'القحطاني', 'salman@example.com', 'الفيلا', '٠٥٥١٢٣٤٥٦٧', 'EAAGm0PX4ZCpsBAK', 'SECRETTOKEN', self::SECRET, $this->integration->uuid,
            'cdn.example.com', 'top-secret-bearer', 'custom-secret-value', 'HBgLOTY2', 'wsla/webhook'] as $needle) {
            $this->assertStringNotContainsString($needle, $stored, "'{$needle}' reached storage");
        }

        $this->assertSame([], SampleScrubber::leaks(WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->firstOrFail()->payload));

        // What a parser author needs survives: key names, types, enumerated words, an id's prefix and length, a timestamp.
        $payload = WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->firstOrFail()->payload;
        $this->assertSame('text', $payload['type']);
        $this->assertSame('delivered', $payload['status']);
        $this->assertArrayHasKey('body', $payload['data']['text']);
        $this->assertSame('[text:'.mb_strlen('رقمي ٠٥٥١٢٣٤٥٦٧ وأبغى الفيلا').']', $payload['data']['text']['body']);
        $this->assertStringStartsWith('[id:wamid.', $payload['data']['messageId']);
        $this->assertSame(1766600000, $payload['data']['timestamp']);
        $this->assertSame('[redacted]', $payload['data']['access_token']);
        $this->assertArrayHasKey('[key]', $payload['data']['phone_numbers'], 'a number used as a key is a person too');
    }

    public function test_headers_are_kept_by_name_only(): void
    {
        $this->deliver(['x' => 1], ['Authorization' => 'Bearer top-secret-bearer', 'X-Provider-Signature' => 'sig-abc-123', 'Cookie' => 'a=b'])->assertOk();

        $detail = json_decode((string) WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->value('detail'), true);

        $this->assertContains('x-provider-signature', $detail['header_names']);
        $this->assertSame('application/json', $detail['content_type']);
        $encoded = json_encode($detail);
        $this->assertStringNotContainsString('sig-abc-123', $encoded);
        $this->assertStringNotContainsString('top-secret-bearer', $encoded);
        $this->assertArrayNotHasKey('headers', $detail);
    }

    public function test_a_body_that_is_not_json_is_kept_as_a_length_only(): void
    {
        $this->call('POST', '/api/v1/integrations/wsla/webhook/'.$this->integration->uuid.'/'.self::SECRET, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'مرحبا من 966551234567')->assertOk();

        $this->assertSame(['raw' => '[text:'.mb_strlen('مرحبا من 966551234567').']'], WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->firstOrFail()->payload);
    }

    public function test_the_answer_cannot_be_cached_or_indexed(): void
    {
        $this->deliver(['x' => 1])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    // ------------------------------------------------ short retention

    public function test_captures_are_purged_after_their_short_retention_and_the_purge_is_scheduled(): void
    {
        $this->deliver(['n' => 1])->assertOk();
        $this->deliver(['n' => 2])->assertOk();
        $old = WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->orderBy('id')->first();
        DB::table('whatsapp_events')->where('id', $old->id)->update(['created_at' => now()->subHours((int) config('retention.wsla_capture_hours') + 1)]);

        $this->artisan('wsla:purge-captures', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->count());

        $this->artisan('wsla:purge-captures')->assertSuccessful();
        $left = WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->get();
        $this->assertCount(1, $left);
        $this->assertSame(2, $left->first()->payload['n']);

        $scheduled = collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains((string) $e->command, 'wsla:purge-captures'));
        $this->assertTrue($scheduled, 'the purge runs on a schedule, not by hand');
        $this->assertTrue(config('retention.wsla_capture_hours') <= 72, 'hours, not weeks');
        $this->assertInstanceOf(PurgeWslaCaptures::class, Artisan::all()['wsla:purge-captures']);
    }

    public function test_the_text_of_a_long_unplaced_message_is_dropped_but_the_row_stays(): void
    {
        DB::table('wsla_events')->insert([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $this->a['tenant']->id, 'integration_id' => $this->integration->id, 'kind' => 'incoming_message',
            'dedupe_key' => 'old', 'outcome' => 'needs_assignment', 'body' => 'نص قديم', 'created_at' => now()->subDays((int) config('retention.wsla_waiting_days') + 1),
        ]);

        $this->artisan('wsla:purge-captures')->assertSuccessful();

        $row = DB::table('wsla_events')->where('dedupe_key', 'old')->first();
        $this->assertNull($row->body);
        $this->assertSame('needs_assignment', $row->outcome);
    }

    // ------------------------------------------------ who may read a sample

    public function test_a_workspace_never_reads_a_capture_not_even_its_own(): void
    {
        $this->deliver(['mine' => 'alpha'])->assertOk();

        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp/wsla-captures')->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/super-admin/wsla/captures')->assertNotFound();
        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/super-admin/wsla/captures')->assertNotFound();
        $this->assertSame(1, WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->count());
    }

    public function test_the_platform_owner_reads_samples_across_workspaces_with_the_parser_status_and_can_purge(): void
    {
        $other = $this->connect($this->b['tenant'], 'B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3');
        $this->deliver(['type' => 'text', 'text' => 'سري'])->assertOk();
        $this->deliver(['type' => 'status'], [], $other, 'B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3')->assertOk();
        $owner = $this->makePlatformOwner();

        $data = $this->actingAs($owner)->getJson('/api/v1/super-admin/wsla/captures')->assertOk()->json('data');

        $this->assertFalse($data['parsers_registered'], 'the screen says plainly that no parser exists');
        $this->assertCount(2, $data['captures']);
        $this->assertEqualsCanonicalizing(['Hard Alpha', 'Hard Beta'], collect($data['captures'])->pluck('workspace')->all());
        $this->assertSame('quarantined', $data['captures'][0]['outcome']);
        $this->assertStringNotContainsString('سري', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(self::SECRET, json_encode($data));

        $this->actingAs($owner)->deleteJson('/api/v1/super-admin/wsla/captures')->assertOk()->assertJsonPath('data.purged', 2);
        $this->assertSame(0, WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->count());
    }

    // ------------------------------------------------ secret rotation

    public function test_rotating_the_address_kills_the_old_secret_and_drops_the_captures_taken_under_it(): void
    {
        $other = $this->connect($this->b['tenant'], 'B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3');
        $this->deliver(['n' => 1])->assertOk();
        $this->deliver(['n' => 2], [], $other, 'B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3B3b3')->assertOk();

        $url = $this->actingAs($this->a['admin'])->postJson('/api/v1/integrations/whatsapp/rotate-wsla-webhook')->assertOk()->json('data.webhook_url');

        $this->deliver(['n' => 3])->assertNotFound();
        $this->postJson(parse_url($url, PHP_URL_PATH), ['n' => 4])->assertOk();

        // Only this workspace's older captures went; the other workspace's stayed.
        $captures = WhatsappEvent::withoutGlobalScopes()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->get();
        $this->assertEqualsCanonicalizing([$this->a['tenant']->id, $this->b['tenant']->id], $captures->pluck('tenant_id')->all());
        $this->assertSame([4], $captures->where('tenant_id', $this->a['tenant']->id)->pluck('payload.n')->all());

        $this->assertNotNull($this->asTenant($this->a['tenant'], fn () => Integration::query()->where('provider', 'whatsapp')->first()->config['wsla_secret_rotated_at'] ?? null));
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'integration.wsla_webhook_rotated')->where('tenant_id', $this->a['tenant']->id)->exists());
        $this->actingAs($this->b['admin'])->postJson('/api/v1/integrations/whatsapp/rotate-wsla-webhook')->assertOk();
        $this->assertSame(1, WhatsappEvent::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->count());
    }

    // ------------------------------------------------ the address never leaks to a log or an error tracker

    public function test_the_address_secret_is_taken_out_of_text_and_of_an_error_report(): void
    {
        $url = 'https://mohtam.pro/api/v1/integrations/wsla/webhook/11111111-2222-4333-8444-555555555555/'.self::SECRET.'?x=1';

        $this->assertSame('https://mohtam.pro/api/v1/integrations/wsla/webhook/[redacted]?x=1', SecretAddressScrubber::text($url));
        $this->assertSame('/api/v1/leads', SecretAddressScrubber::text('/api/v1/leads'));

        $event = Event::createEvent();
        $event->setRequest(['url' => $url, 'headers' => ['Referer' => [$url], 'Host' => 'mohtam.pro']]);
        $event->setMessage("No route {$url}");
        $event->setTransaction("POST {$url}");

        $clean = SecretAddressScrubber::beforeSend($event);

        $this->assertStringNotContainsString(self::SECRET, json_encode($clean->getRequest()));
        $this->assertStringNotContainsString(self::SECRET, (string) $clean->getMessage());
        $this->assertStringNotContainsString(self::SECRET, (string) $clean->getTransaction());
        $this->assertSame([SecretAddressScrubber::class, 'beforeSend'], config('sentry.before_send'));
        $this->assertSame([SecretAddressScrubber::class, 'beforeSend'], config('sentry.before_send_transaction'));
    }

    public function test_every_front_door_logs_the_webhook_address_without_its_secret_and_without_a_referer(): void
    {
        foreach (['api.conf', 'spa.conf', 'edge.mohtam.conf.example'] as $file) {
            $conf = file_get_contents(base_path("../docker/nginx/{$file}"));

            $this->assertStringContainsString('log_format wsla_safe', $conf, "{$file} has the redacting format");
            $this->assertStringContainsString('${wsla_head}[redacted]', $conf, "{$file} redacts the secret part");
            $this->assertMatchesRegularExpression('/access_log\s+\S+\s+wsla_safe;/', $conf, "{$file} uses it");
            $this->assertStringNotContainsString('$http_referer', $conf, "{$file} never writes a Referer");
            $this->assertStringNotContainsString('$request"', $conf, "{$file} never writes the raw request line");
        }
    }

    public function test_the_application_never_writes_the_secret_to_its_own_log(): void
    {
        $log = storage_path('logs/laravel.log');
        file_exists($log) && file_put_contents($log, '');

        $this->deliver(['x' => 1], [], null, str_repeat('Z', 44))->assertNotFound();
        $this->deliver(['x' => 1])->assertOk();

        $text = file_exists($log) ? (string) file_get_contents($log) : '';
        $this->assertStringNotContainsString(self::SECRET, $text);
        $this->assertStringNotContainsString(str_repeat('Z', 44), $text);
    }
}
