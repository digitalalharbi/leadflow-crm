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

        // X has no app of the platform's: nothing to register, nothing to check.
        $x = $rows->firstWhere('provider', 'x');
        $this->assertTrue($x['per_workspace']);
        $this->assertSame([], $x['keys']);
        $this->assertFalse($x['ready']);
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
        $this->save(['tiktok.app_id' => 'tt-id-1', 'tiktok.app_secret' => 'tt-secret']);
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
}
