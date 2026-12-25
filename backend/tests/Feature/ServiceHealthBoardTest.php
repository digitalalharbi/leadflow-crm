<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The owner's per-platform health across workspaces: counts and classes only, never a message or a workspace name. */
class ServiceHealthBoardTest extends TestCase
{
    use RefreshDatabase;

    private function connect(array $tenant, string $platform, string $mode, ?string $error = null): void
    {
        app(TenantContext::class)->withTenant($tenant['tenant'], fn () => AdConnection::create([
            'platform' => $platform, 'mode' => $mode, 'credentials' => ['access_token' => 'tok-secret'], 'is_active' => true,
            'last_error' => $error, 'last_sync_ok_at' => $error ? null : now()->subHour(),
        ]));
    }

    public function test_a_company_user_gets_404_on_the_service_health_board(): void
    {
        $a = $this->provisionTenant('Alpha Realty');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/service-health')->assertNotFound();
    }

    public function test_the_owner_sees_live_and_sandbox_counts_and_classified_failures_without_names_or_messages(): void
    {
        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Alpha Realty');
        $b = $this->provisionTenant('Beta Realty');
        $this->connect($a, 'meta', 'live');
        $this->connect($b, 'meta', 'sandbox', 'Token expired for account act_999 Alpha Realty');

        $body = $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertOk();
        $meta = collect($body->json('data.platforms'))->firstWhere('platform', 'meta');

        $this->assertSame(2, $meta['connections']);
        $this->assertSame(1, $meta['live']);
        $this->assertSame(1, $meta['sandbox']);
        $this->assertSame(1, $meta['failing']);
        $this->assertSame(0.5, $meta['error_rate']);
        $this->assertSame(['sign_in' => 1], $meta['error_classes']);
        $this->assertNotNull($meta['last_sync_ok_at']);
        $raw = $body->getContent();
        $this->assertStringNotContainsString('act_999', $raw);
        $this->assertStringNotContainsString('Alpha Realty', $raw);
        $this->assertStringNotContainsString('tok-secret', $raw);
    }

    private function mail(int $tenantId, string $status, ?string $error = null, string $at = 'now'): void
    {
        DB::table('email_deliveries')->insert([
            'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'to_email' => 'x@example.com', 'subject' => 's', 'html' => 'h', 'provider' => 'smtp',
            'status' => $status, 'last_error' => $error, 'created_at' => $at === 'now' ? now() : now()->modify($at), 'updated_at' => now(),
        ]);
    }

    public function test_token_expiry_is_the_soonest_known_date_and_a_dash_when_no_connection_records_one(): void
    {
        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Alpha Realty');
        $b = $this->provisionTenant('Beta Realty');
        $this->connect($a, 'meta', 'live');
        $this->connect($b, 'tiktok', 'live');
        app(TenantContext::class)->withTenant($a['tenant'], fn () => AdConnection::create([
            'platform' => 'snapchat', 'mode' => 'live', 'is_active' => true, 'credentials' => ['access_token' => 'tok-secret', 'expires_at' => now()->addDays(3)->toIso8601String()],
        ]));

        $body = $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertOk();
        $by = collect($body->json('data.platforms'))->keyBy('platform');

        $this->assertNull($by['meta']['token_expires_at']);
        $this->assertNull($by['meta']['tokens_expiring']);
        $this->assertNotNull($by['snapchat']['token_expires_at']);
        $this->assertSame(1, $by['snapchat']['tokens_expiring']);
        $this->assertStringNotContainsString('tok-secret', $body->getContent());
    }

    public function test_rejected_signatures_are_a_dash_when_no_webhook_arrived_and_a_count_when_some_did(): void
    {
        $owner = $this->makePlatformOwner();

        $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertOk()->assertJsonPath('data.signatures.rejected_7d', null);

        DB::table('whatsapp_events')->insert([
            ['tenant_id' => null, 'event_id' => 'r1', 'event_type' => 'rejected', 'phone_number_id' => 'pn-1', 'outcome' => 'bad_signature', 'occurrences' => 4, 'last_seen_at' => now(), 'created_at' => now()],
            ['tenant_id' => null, 'event_id' => 'm1', 'event_type' => 'message', 'occurrences' => 1, 'last_seen_at' => now(), 'created_at' => now()],
            ['tenant_id' => null, 'event_id' => 'r-old', 'event_type' => 'rejected', 'phone_number_id' => 'pn-2', 'outcome' => 'unknown_sender', 'occurrences' => 50, 'last_seen_at' => now()->subDays(30), 'created_at' => now()->subDays(30)],
        ]);

        $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertOk()->assertJsonPath('data.signatures.rejected_7d', 4);
    }

    public function test_platform_sending_is_null_when_nothing_was_sent_failing_while_sign_in_keeps_failing_and_ok_after_a_later_send(): void
    {
        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Alpha Realty');
        $id = $a['tenant']->id;

        $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertJsonPath('data.sending.state', null)->assertJsonPath('data.sending.sent_7d', null);

        $this->mail($id, 'failed', 'Failed to authenticate on SMTP server', '-2 hours');
        $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertJsonPath('data.sending.state', 'failing')->assertJsonPath('data.sending.failed_7d', 1);

        $this->mail($id, 'sent');
        $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertJsonPath('data.sending.state', 'degraded')->assertJsonPath('data.sending.sent_7d', 1);
    }

    public function test_a_company_user_cannot_read_the_signature_or_sending_signals(): void
    {
        $a = $this->provisionTenant('Alpha Realty');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/service-health')->assertNotFound()->assertJsonMissingPath('data.sending')->assertJsonMissingPath('data.signatures');
    }
}
