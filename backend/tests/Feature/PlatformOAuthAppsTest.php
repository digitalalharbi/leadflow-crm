<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformAppCatalog;
use App\Domain\Platform\PlatformSettings;
use App\Models\AdConnection;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The per-provider app screens of the platform console: owner only, nothing secret on the way out, the addresses come
 * from the configured URL, the check calls only a token endpoint with a code that cannot be real, and the workspaces it
 * lists are named with a state and nothing they hold.
 */
class PlatformOAuthAppsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makePlatformOwner();
        Cache::flush();
    }

    private function save(array $values): void
    {
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => $values])->assertOk();
    }

    private function provider(string $name): array
    {
        $rows = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk()->json('data.providers');

        return collect($rows)->firstWhere('provider', $name);
    }

    public function test_a_company_user_gets_404_on_every_route_of_the_screens(): void
    {
        $a = $this->provisionTenant('Alpha Realty');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/oauth-apps')->assertNotFound();
        $this->actingAs($a['admin'])->postJson('/api/v1/super-admin/oauth-apps/meta/test')->assertNotFound();
    }

    public function test_every_provider_has_a_screen_and_every_checklist_line_names_its_kind(): void
    {
        $rows = collect($this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk()->json('data.providers'));

        $this->assertEqualsCanonicalizing(['meta', 'tiktok', 'snapchat', 'linkedin', 'google_ads', 'google_sheets', 'x', 'gmail', 'outlook'], $rows->pluck('provider')->all());

        foreach ($rows as $row) {
            $this->assertNotEmpty($row['checklist'], $row['provider']);
            foreach ($row['checklist'] as $line) {
                $this->assertContains($line['kind'], PlatformAppCatalog::KINDS);
            }
        }

        // X's app is the platform's like every other: a consumer pair in the console, no longer typed by each workspace.
        $x = $rows->firstWhere('provider', 'x');
        $this->assertFalse($x['per_workspace']);
        $this->assertSame(['x.consumer_key', 'x.consumer_secret'], array_column($x['keys'], 'key'));
        $this->assertFalse($x['ready']);
        $this->assertSame('AWAITING_CREDENTIALS', $x['status']);
    }

    public function test_the_addresses_follow_the_configured_url_and_the_secret_and_whole_id_never_leave(): void
    {
        config(['integrations.app_url' => 'https://crm.example.test']);
        $this->save(['meta.app_id' => '1234567890', 'meta.app_secret' => 'TOP-SECRET-VALUE-9f2c', 'meta.verify_token' => 'VERIFY-TOKEN-7731']);

        $response = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk();
        foreach (['TOP-SECRET-VALUE-9f2c', 'VERIFY-TOKEN-7731', '1234567890'] as $leak) {
            $this->assertStringNotContainsString($leak, $response->getContent());
        }

        $meta = $this->provider('meta');
        $this->assertTrue($meta['ready']);
        $keys = collect($meta['keys'])->keyBy('key');
        $this->assertSame('••••7890', $keys['meta.app_id']['mask']);
        $this->assertTrue($keys['meta.app_secret']['configured']);
        $this->assertNull($keys['meta.app_secret']['value']);

        $this->assertContains('https://crm.example.test/api/v1/integrations/meta/webhook', $meta['addresses']['webhook']);
        $this->assertContains('https://crm.example.test/api/v1/oauth/ads/meta/callback', $meta['addresses']['redirect']);
        $this->assertContains('https://crm.example.test/api/v1/oauth/mailbox/gmail/callback', $this->provider('gmail')['addresses']['redirect']);
        $this->assertContains('https://crm.example.test/api/v1/oauth/mailbox/outlook/callback', $this->provider('outlook')['addresses']['redirect']);
    }

    public function test_the_check_without_keys_calls_nothing_and_says_incomplete(): void
    {
        Http::fake();

        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/snapchat/test')->assertOk()->assertJsonPath('data.result.code', 'incomplete');
        Http::assertNothingSent();
    }

    public function test_the_check_reads_only_the_token_endpoint_answer_and_keeps_no_reply(): void
    {
        $this->save(['snapchat.client_id' => 'snap-id-1', 'snapchat.client_secret' => 'snap-secret-xyz']);
        $this->save([
            'mailbox.google_client_id' => 'g-id-1.apps.googleusercontent.com', 'mailbox.google_client_secret' => 'g-secret',
            'mailbox.microsoft_client_id' => 'ms-id-1', 'mailbox.microsoft_client_secret' => 'ms-secret',
        ]);

        Http::fake([
            'accounts.snapchat.com/*' => Http::response(['error' => 'invalid_grant', 'detail' => 'echo snap-secret-xyz'], 400),
            'oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_client'], 401),
            'login.microsoftonline.com/*' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/snapchat/test')->assertOk()->assertJsonPath('data.result.code', 'accepted');
        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/gmail/test')->assertOk()->assertJsonPath('data.result.code', 'rejected');
        $reply = $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/outlook/test')->assertOk()->assertJsonPath('data.result.code', 'accepted');
        $this->assertStringNotContainsString('snap-secret-xyz', $reply->getContent());

        // Every request was a token request with the placeholder code: no customer, account or lead was touched.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/oauth2/v2.0/token') && $r['code'] === 'mohtam-app-check' && $r['grant_type'] === 'authorization_code');
        Http::assertSentCount(3);

        // The last answer is remembered as a code word, and the trail names the provider and the word, never a value.
        $this->assertSame('rejected', $this->provider('gmail')['last_check']['code']);
        $logs = PlatformAuditLog::where('action', 'platform.settings.tested')->get();
        $this->assertCount(3, $logs);
        $this->assertStringNotContainsString('snap-secret-xyz', json_encode($logs->map->changes));
    }

    public function test_tiktok_and_x_say_they_cannot_be_checked_instead_of_pretending(): void
    {
        $this->save(['tiktok.app_id' => 'tt-id-1', 'tiktok.app_secret' => 'tt-secret', 'x.consumer_key' => 'x-consumer-1', 'x.consumer_secret' => 'x-secret']);
        Http::fake();

        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/tiktok/test')->assertOk()->assertJsonPath('data.result.code', 'unchecked');
        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/x/test')->assertOk()->assertJsonPath('data.result.code', 'unchecked');
        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/oauth-apps/nope/test')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_the_old_group_route_still_checks_google_ads(): void
    {
        $this->save(['google_ads.client_id' => 'abc.apps.googleusercontent.com', 'google_ads.client_secret' => 's', 'google_ads.developer_token' => 'dev-token']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_client'], 401)]);

        $this->actingAs($this->owner)->postJson('/api/v1/super-admin/settings/google/test')->assertOk()->assertJsonPath('data.result.code', 'rejected');
        $this->assertSame('rejected', $this->provider('google_ads')['last_check']['code']);
    }

    public function test_connection_status_counts_every_workspace_but_one_workspace_cannot_see_another_or_the_screen(): void
    {
        $a = $this->provisionTenant('Alpha Realty');
        $b = $this->provisionTenant('Beta Realty');
        $tenants = app(TenantContext::class);

        $tenants->withTenant($a['tenant'], fn () => AdConnection::create([
            'platform' => 'snapchat', 'credentials' => ['access_token' => 'ALPHA-ACCESS-TOKEN'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true,
        ]));
        $tenants->withTenant($b['tenant'], fn () => AdConnection::create([
            'platform' => 'snapchat', 'credentials' => ['access_token' => 'BETA-ACCESS-TOKEN'], 'config' => ['via' => 'oauth', 'needs_reconnect' => true], 'mode' => 'live', 'is_active' => true,
        ]));
        // Written plainly: the provider enum learns Gmail only with the mailbox work, and this screen reads the column.
        \DB::table('integrations')->insert(['uuid' => (string) Str::uuid(), 'tenant_id' => $a['tenant']->id, 'provider' => 'gmail', 'name' => 'Gmail', 'status' => 'connected', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk();
        foreach (['ALPHA-ACCESS-TOKEN', 'BETA-ACCESS-TOKEN'] as $token) {
            $this->assertStringNotContainsString($token, $response->getContent());
        }

        $snap = $this->provider('snapchat')['workspaces'];
        $this->assertSame(2, $snap['total']);
        $this->assertSame(1, $snap['connected']);
        $this->assertSame(1, $snap['reconnect']);
        // Trouble first, and each workspace by name and state only.
        $this->assertSame('Beta Realty', $snap['workspaces'][0]['name']);
        $this->assertSame('reconnect', $snap['workspaces'][0]['state']);
        $this->assertSame(['name', 'state', 'at'], array_keys($snap['workspaces'][0]));

        $this->assertSame(1, $this->provider('gmail')['workspaces']['connected']);
        $this->assertSame(0, $this->provider('outlook')['workspaces']['total']);

        // A company admin of either workspace is turned away: the cross-workspace view is the platform owner's alone.
        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/oauth-apps')->assertNotFound();
        $this->actingAs($b['admin'])->getJson('/api/v1/super-admin/oauth-apps')->assertNotFound();
    }

    public function test_every_console_key_of_a_provider_is_a_known_setting(): void
    {
        foreach (PlatformAppCatalog::providers() as $provider) {
            foreach (PlatformAppCatalog::required($provider) as $key) {
                $this->assertTrue(PlatformSettings::known($key), "$provider needs unknown key $key");
            }
        }
    }

    public function test_an_app_is_missing_then_awaiting_review_then_ready_and_the_review_is_the_owners_word(): void
    {
        $this->assertSame('missing', $this->provider('snapchat')['state']);

        $this->save(['snapchat.client_id' => 'snap-id-1', 'snapchat.client_secret' => 'snap-secret-xyz']);
        $snap = $this->provider('snapchat');
        $this->assertSame('awaiting_review', $snap['state']);
        $this->assertTrue($snap['ready']);
        $this->assertSame(['key' => 'snapchat.review_status', 'value' => null], $snap['review']);

        $this->save(['snapchat.review_status' => 'approved']);
        $this->assertSame('ready', $this->provider('snapchat')['state']);

        // An app with no review of its own is ready as soon as its keys are.
        $this->save(['mailbox.microsoft_client_id' => 'ms-id-1', 'mailbox.microsoft_client_secret' => 'ms-secret']);
        $this->assertSame('ready', $this->provider('outlook')['state']);
        $this->assertNull($this->provider('outlook')['review']);
        $this->assertSame('missing', $this->provider('x')['state']);

        // Nothing but the two words is accepted for a review.
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['snapchat.review_status' => 'yes please']])->assertUnprocessable();
        $this->save(['snapchat.review_status' => null]);
        $this->assertSame('awaiting_review', $this->provider('snapchat')['state']);
    }

    public function test_replacing_an_app_id_asks_connected_workspaces_to_approve_again_but_a_new_secret_does_not(): void
    {
        $a = $this->provisionTenant('Alpha Realty');
        $b = $this->provisionTenant('Beta Realty');
        $tenants = app(TenantContext::class);
        $this->save(['snapchat.client_id' => 'snap-id-1', 'snapchat.client_secret' => 'snap-secret-1']);

        $tenants->withTenant($a['tenant'], fn () => AdConnection::create(['platform' => 'snapchat', 'credentials' => ['refresh_token' => 'ALPHA-REFRESH'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]));
        // A hand-entered connection is not an approval: replacing the platform's app changes nothing for it.
        $tenants->withTenant($b['tenant'], fn () => AdConnection::create(['platform' => 'snapchat', 'credentials' => ['refresh_token' => 'BETA-HAND'], 'config' => [], 'mode' => 'live', 'is_active' => true]));
        $tenants->withTenant($b['tenant'], fn () => AdConnection::create(['platform' => 'tiktok', 'credentials' => ['access_token' => 'BETA-TT'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]));

        $flag = fn ($tenant, string $platform) => $tenants->withTenant($tenant, fn () => AdConnection::query()->where('platform', $platform)->first()->setting('needs_reconnect'));

        // Same app, new secret: every grant stays valid, nobody is asked for anything.
        $this->save(['snapchat.client_secret' => 'snap-secret-2']);
        $this->assertNotTrue($flag($a['tenant'], 'snapchat'));
        $this->assertSame(0, $this->provider('snapchat')['rotations'][0]['reapproved']);

        // A different app: the approvals made under the old one cannot be renewed.
        $this->save(['snapchat.client_id' => 'snap-id-2']);
        $this->assertTrue($flag($a['tenant'], 'snapchat'));
        $this->assertNotTrue($flag($b['tenant'], 'snapchat'));
        $this->assertNotTrue($flag($b['tenant'], 'tiktok'));
        $this->assertSame('app_changed', $tenants->withTenant($a['tenant'], fn () => AdConnection::query()->where('platform', 'snapchat')->first()->setting('reconnect_reason')));

        $snap = $this->provider('snapchat');
        $this->assertSame(1, $snap['workspaces']['reconnect']);
        $this->assertSame(1, $snap['rotations'][0]['reapproved']);
        $this->assertSame(['snapchat.client_id'], $snap['rotations'][0]['keys']);

        // The record names keys and counts, never a value.
        $body = json_encode($this->provider('snapchat'));
        foreach (['snap-id-1', 'snap-id-2', 'snap-secret-1', 'snap-secret-2', 'ALPHA-REFRESH'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_the_last_error_is_shown_without_anything_that_looks_like_a_credential(): void
    {
        $a = $this->provisionTenant('Alpha Realty');
        app(TenantContext::class)->withTenant($a['tenant'], function () {
            $c = AdConnection::create(['platform' => 'linkedin', 'credentials' => ['access_token' => 'x'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]);
            $c->forceFill(['last_error' => 'invalid token AQXdSP7Zk3pQw9LmN2vB8rT5yU1iO6eH4aGfJc0DsKxW in request'])->save();
        });

        $errors = $this->provider('linkedin')['workspaces']['last_error'];
        $this->assertSame('Alpha Realty', $errors['workspace']);
        $this->assertSame('invalid token … in request', $errors['text']);
        $this->assertNull($this->provider('outlook')['workspaces']['last_error']);
    }

    public function test_the_platform_mail_service_has_its_own_state_and_never_returns_the_password(): void
    {
        $rows = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk()->json('data.services');
        $mail = collect($rows)->firstWhere('service', 'mail');
        $this->assertSame('missing', $mail['state']);

        $this->save(['mail.from_address' => 'no-reply@example.test', 'mail.smtp_host' => 'smtp.example.test', 'mail.smtp_username' => 'u', 'mail.smtp_password' => 'MAIL-PASSWORD-123']);
        $response = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk();
        $this->assertStringNotContainsString('MAIL-PASSWORD-123', $response->getContent());
        $this->assertSame('ready', collect($response->json('data.services'))->firstWhere('service', 'mail')['state']);
    }
}
