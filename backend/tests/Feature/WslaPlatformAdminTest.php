<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformSettings;
use App\Domain\Platform\WslaPlatformStatus;
use App\Models\AuditLog;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Whatsapp\WhatsappManager;
use App\Services\Whatsapp\WhatsappSender;
use App\Services\Whatsapp\WslaWhatsappProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The shared WSLA provider is managed from the platform console. The workspace keeps its own number and its own
 * write-only token; the console owns where WSLA is reached, its limits, its approval and who may enter a token.
 */
class WslaPlatformAdminTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'wsla-token-0123456789ABCDEF';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = $this->makePlatformOwner();
    }

    private function save(array $values)
    {
        return $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => $values]);
    }

    private function connect($tenant): Integration
    {
        return $this->asTenant($tenant, fn () => Integration::create([
            'provider' => 'whatsapp',
            'name' => 'WhatsApp Business',
            'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => self::TOKEN, 'wsla_webhook_secret' => str_repeat('S', 48)],
            'is_active' => true,
        ]));
    }

    public function test_a_tenant_gets_404_on_the_console_routes_and_cannot_write_wsla_settings(): void
    {
        $a = $this->provisionTenant('Wsla Admin Alpha');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/settings')->assertNotFound();
        $this->actingAs($a['admin'])->patchJson('/api/v1/super-admin/settings', ['values' => ['wsla.base_url' => 'https://evil.example']])->assertNotFound();
        $this->assertDatabaseCount('platform_settings', 0);
        $this->assertSame('https://api.wsla.io', config('services.wsla.base_url'));
    }

    public function test_with_nothing_saved_the_config_values_still_run_and_the_status_is_awaiting_credentials(): void
    {
        $payload = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/settings')->assertOk()->json('data');

        $this->assertSame('AWAITING_CREDENTIALS', $payload['wsla']['status']);
        $this->assertSame('https://api.wsla.io', $payload['wsla']['base_url']);
        $this->assertSame(15, $payload['wsla']['limits']['timeout_seconds']);
        $this->assertFalse($payload['wsla']['limits']['per_lead_per_minute_from_console']);
        $this->assertSame('admin', $payload['wsla']['token_policy']);

        $byKey = collect($payload['settings'])->keyBy('key');
        $this->assertSame('server', $byKey['wsla.base_url']['source']);
        $this->assertSame(['submitted', 'approved'], $byKey['wsla.review_status']['options']);
        $this->assertSame(['admin', 'locked'], $byKey['wsla.token_policy']['options']);
    }

    public function test_a_console_address_is_the_one_wsla_is_called_on_and_clearing_it_falls_back_to_config(): void
    {
        $a = $this->provisionTenant('Wsla Admin Route');
        $integration = $this->connect($a['tenant']);

        Http::fake(['*' => Http::response(['templates' => []], 200)]);

        $this->save(['wsla.base_url' => 'https://wsla.console.example'])->assertOk();
        app(PlatformSettings::class)->apply();
        $this->asTenant($a['tenant'], fn () => app(WslaWhatsappProvider::class)->templates($integration));
        $this->assertStringStartsWith('https://wsla.console.example/api/oficial/', Http::recorded()->last()[0]->url());

        $this->save(['wsla.base_url' => null])->assertOk();
        app(PlatformSettings::class)->apply();
        $this->asTenant($a['tenant'], fn () => app(WslaWhatsappProvider::class)->templates($integration));
        $this->assertStringStartsWith('https://api.wsla.io/api/oficial/', Http::recorded()->last()[0]->url());
    }

    public function test_an_address_that_is_not_https_is_refused(): void
    {
        $this->save(['wsla.base_url' => 'http://insecure.example'])->assertStatus(422);
        $this->save(['wsla.base_url' => 'https://a.example/path?x=1'])->assertStatus(422);
        $this->assertDatabaseCount('platform_settings', 0);
    }

    public function test_the_status_words_follow_the_owners_record_and_never_claim_more(): void
    {
        $status = app(WslaPlatformStatus::class);
        $this->assertSame('AWAITING_CREDENTIALS', $status->state());

        $this->save(['wsla.review_status' => 'submitted'])->assertOk();
        $this->assertSame('AWAITING_PROVIDER_APPROVAL', $status->state());

        $this->save(['wsla.review_status' => 'approved'])->assertOk();
        $this->assertSame('READY_TO_CONNECT', $status->state());

        $report = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/readiness')->assertOk()->json('data.providers');
        $this->assertSame('READY_TO_CONNECT', collect($report)->firstWhere('provider', 'wsla')['status']);
        $this->assertNotContains('LIVE_VERIFIED', array_column($report, 'status'));
    }

    public function test_the_secret_token_and_phone_of_a_workspace_never_appear_in_any_console_response(): void
    {
        $a = $this->provisionTenant('Wsla Admin Secrets');
        $this->connect($a['tenant']);

        $responses = [
            $this->actingAs($this->owner)->getJson('/api/v1/super-admin/settings')->assertOk()->getContent(),
            $this->save(['wsla.timeout' => 20])->assertOk()->getContent(),
            $this->actingAs($this->owner)->getJson('/api/v1/super-admin/readiness')->assertOk()->getContent(),
        ];

        foreach ($responses as $body) {
            $this->assertStringNotContainsString(self::TOKEN, $body);
            $this->assertStringNotContainsString(str_repeat('S', 48), $body);
        }

        // The shared status counts the workspace, by name and state only.
        $wsla = json_decode($responses[0], true)['data']['wsla']['workspaces'];
        $this->assertSame(1, $wsla['connected']);
        $this->assertSame(['name', 'state'], array_keys($wsla['workspaces'][0]));
    }

    public function test_a_change_leaves_an_audit_entry_with_keys_and_no_values(): void
    {
        $this->save(['wsla.base_url' => 'https://wsla.console.example', 'wsla.timeout' => 25])->assertOk();

        $entry = PlatformAuditLog::query()->where('action', 'platform.wsla.updated')->latest('id')->first();
        $this->assertNotNull($entry);
        $this->assertEqualsCanonicalizing(['wsla.base_url', 'wsla.timeout'], $entry->changes['set']);
        $this->assertStringNotContainsString('console.example', json_encode($entry->changes));
        $this->assertSame(1, PlatformAuditLog::query()->where('action', 'platform.settings.updated')->count());

        $stored = PlatformSetting::query()->where('key', 'wsla.base_url')->first();
        $this->assertNotSame('https://wsla.console.example', $stored->getRawOriginal('value'), 'stored encrypted');
    }

    public function test_a_locked_policy_stops_new_tokens_but_the_existing_connection_keeps_working(): void
    {
        $a = $this->provisionTenant('Wsla Admin Policy');
        $this->connect($a['tenant']);

        $this->save(['wsla.token_policy' => 'locked'])->assertOk();
        app(PlatformSettings::class)->apply();

        $this->actingAs($a['admin'])->patchJson('/api/v1/integrations/whatsapp', ['provider' => 'wsla', 'wsla_token' => 'another-token-0123456789'])
            ->assertForbidden();

        $shown = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/whatsapp')->assertOk();
        $this->assertTrue($shown->json('data.wsla_token_locked'));
        $this->assertTrue($shown->json('data.has_wsla_token'));
        $this->assertSame('CDEF', $shown->json('data.wsla_token_last4'));
        $this->assertStringNotContainsString(self::TOKEN, $shown->getContent());

        $integration = $this->asTenant($a['tenant'], fn () => Integration::query()->where('provider', 'whatsapp')->first());
        $this->assertTrue(app(WhatsappManager::class)->isLive($integration));
    }

    public function test_an_open_policy_saves_the_token_write_only_and_audits_that_it_was_set(): void
    {
        $a = $this->provisionTenant('Wsla Admin Open');

        $response = $this->actingAs($a['admin'])->patchJson('/api/v1/integrations/whatsapp', ['provider' => 'wsla', 'wsla_token' => self::TOKEN])->assertOk();
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertSame('CDEF', $response->json('data.wsla_token_last4'));
        $this->assertFalse($response->json('data.wsla_token_locked'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'integration.wsla_token_saved', 'tenant_id' => $a['tenant']->id]);
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('action', 'integration.wsla_token_saved')->get()->filter(fn ($l) => str_contains(json_encode($l->changes), self::TOKEN))->count());
    }

    public function test_a_console_limit_applies_to_wsla_workspaces_only_and_one_tenant_never_sees_anothers_connection(): void
    {
        $a = $this->provisionTenant('Wsla Admin Iso A');
        $b = $this->provisionTenant('Wsla Admin Iso B');
        $this->connect($a['tenant']);

        $this->save(['wsla.messages_per_lead_per_minute' => 2])->assertOk();
        app(PlatformSettings::class)->apply();
        $this->assertSame(2, config('services.wsla.messages_per_lead_per_minute'));

        // Tenant isolation: B has no WhatsApp connection at all, however the platform's own settings change.
        $this->assertNull($this->asTenant($b['tenant'], fn () => Integration::query()->where('provider', 'whatsapp')->first()));
        $this->actingAs($b['admin'])->getJson('/api/v1/integrations/whatsapp')->assertOk()->assertJsonPath('data.has_wsla_token', false);
    }

    public function test_the_console_per_customer_limit_stops_a_second_wsla_message_inside_the_minute(): void
    {
        $a = $this->provisionTenant('Wsla Admin Limit');
        $this->connect($a['tenant']);
        Http::fake(['*' => Http::response(['messageId' => 'wamid.LIMIT'])]);

        $lead = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+966551234567']));
        $template = $this->asTenant($a['tenant'], fn () => MessageTemplate::create([
            'name' => 'ترحيب', 'body' => 'مرحبًا', 'is_active' => true,
            'meta_template_name' => 'welcome_ar', 'meta_language' => 'ar', 'meta_parameters' => [],
        ]));

        $this->save(['wsla.messages_per_lead_per_minute' => 1])->assertOk();
        app(PlatformSettings::class)->apply();
        RateLimiter::clear('wa-send:'.$lead->id);

        $sender = app(WhatsappSender::class);
        $this->asTenant($a['tenant'], fn () => $sender->sendSaved($lead, $template));

        $this->expectExceptionMessage('Too many messages');
        $this->asTenant($a['tenant'], fn () => $sender->sendSaved($lead, $template));
    }
}
