<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdOAuth;
use App\Enums\IntegrationProvider;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The integrations board tells the truth about each connection (awaiting credentials, connected, expiring, failing,
 * backing off, reconnect, paused) with one next action; the daily expiry watch reads the grant's own end; removing an
 * approved connection hands the grant back only where the platform documents it. Fake providers only.
 */
class IntegrationConnectionTruthTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->a = $this->provisionTenant('Alpha Truth');
        $this->b = $this->provisionTenant('Beta Truth');
    }

    private function ads(array $t, string $platform, array $credentials, array $config = [], array $extra = []): AdConnection
    {
        return app(TenantContext::class)->withTenant($t['tenant'], fn () => AdConnection::create([
            'platform' => $platform, 'credentials' => $credentials, 'config' => ['via' => 'oauth'] + $config, 'mode' => 'live', 'is_active' => true,
        ] + $extra));
    }

    private function expiryAlerts(array $t): int
    {
        return $t['admin']->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? null) === 'connection_expiring')->count();
    }

    private function card(array $t, string $key): array
    {
        // Two people in one test: the test client keeps the guard's last user unless it is told to forget it.
        $this->app['auth']->forgetGuards();

        return collect($this->actingAs($t['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', $key);
    }

    public function test_a_platform_without_its_app_keys_is_awaiting_credentials_and_says_so(): void
    {
        config(['integrations.tiktok.app_id' => null, 'integrations.tiktok.app_secret' => null]);

        $card = $this->card($this->a, 'tiktok');

        $this->assertSame('awaiting_credentials', $card['status']);
        $this->assertSame('connect', $card['action']);
        $this->assertFalse($card['oauth_available']);

        config(['integrations.tiktok.app_id' => 'app', 'integrations.tiktok.app_secret' => 'secret']);
        $this->assertSame('idle', $this->card($this->a, 'tiktok')['status']);
        $this->assertTrue($this->card($this->a, 'tiktok')['oauth_available']);
    }

    public function test_an_approved_ad_account_reads_connected_with_a_test_and_not_as_unconnected(): void
    {
        $this->ads($this->a, 'snapchat', ['access_token' => 'tok-secret-1', 'refresh_token' => 'ref-secret-1'], ['access_expires_at' => now()->addHour()->toIso8601String()]);

        $card = $this->card($this->a, 'snapchat');

        $this->assertSame('connected', $card['status']);
        $this->assertSame('test', $card['action']);
        $this->assertSame('ads', $card['test_via']);
        $this->assertNull($card['expires_at'], 'an access token a refresh token renews is not a deadline');
        $this->assertStringNotContainsString('secret-1', json_encode($card));
    }

    public function test_a_grant_ending_within_a_week_is_expiring_and_the_action_is_to_reconnect(): void
    {
        $this->ads($this->a, 'meta', ['access_token' => 'tok-secret-2'], ['expires_at' => now()->addDays(3)->toIso8601String()]);

        $card = $this->card($this->a, 'meta');

        $this->assertSame('expiring', $card['status']);
        $this->assertSame('reconnect', $card['action']);
        $this->assertNotNull($card['expires_at']);
        $this->assertSame('warn', $card['tone']);
    }

    public function test_a_grant_that_ended_or_was_refused_is_reconnect(): void
    {
        $this->ads($this->a, 'linkedin', ['access_token' => 'x', 'refresh_token' => 'y'], ['expires_at' => now()->subDay()->toIso8601String()]);
        $this->ads($this->a, 'snapchat', ['access_token' => 'x', 'refresh_token' => 'y'], ['needs_reconnect' => true, 'reconnect_reason' => 'refresh_refused']);

        foreach (['linkedin', 'snapchat'] as $key) {
            $card = $this->card($this->a, $key);
            $this->assertSame('reconnect', $card['status']);
            $this->assertSame('reconnect', $card['action']);
            $this->assertSame('error', $card['tone']);
        }
    }

    public function test_a_source_that_is_backing_off_shows_until_when_and_offers_a_retry(): void
    {
        $until = now()->addMinutes(20);
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::GoogleAds, 'name' => 'Google Ads', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['developer_token' => 'd', 'refresh_token' => 'r', 'client_id' => 'c', 'client_secret' => 's', 'customer_id' => '1234567890'],
            'last_error' => 'HTTP 503 from platform', 'consecutive_failures' => 3, 'next_attempt_at' => $until,
        ]));

        $card = $this->card($this->a, 'google_ads');

        $this->assertSame('backing_off', $card['status']);
        $this->assertSame('retry', $card['action']);
        $this->assertSame($until->toIso8601String(), $card['backing_off_until']);
    }

    public function test_a_switched_off_source_is_paused_and_offers_resume(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Meta, 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => false,
            'credentials' => ['access_token' => 'tok-secret-3'],
        ]));

        $card = $this->card($this->a, 'meta');

        $this->assertSame('paused', $card['status']);
        $this->assertSame('resume', $card['action']);
    }

    public function test_one_tenant_never_sees_anothers_connection_on_its_card(): void
    {
        $this->ads($this->b, 'meta', ['access_token' => 'tok-secret-b'], ['expires_at' => now()->addDays(2)->toIso8601String()]);

        $card = $this->card($this->a, 'meta');

        $this->assertNotSame('expiring', $card['status']);
        $this->assertNull($card['expires_at']);
        $this->assertNull($card['test_via']);
        $this->assertStringNotContainsString('tok-secret-b', json_encode($this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub')->json()));
        $this->assertSame('expiring', $this->card($this->b, 'meta')['status']);
    }

    public function test_the_daily_watch_warns_about_a_linkedin_refresh_token_that_is_ending_and_only_the_owners_workspace(): void
    {
        // A refresh token does not extend: its own end is the deadline, even though the access token renews.
        $this->ads($this->a, 'linkedin', ['access_token' => 'x', 'refresh_token' => 'y'], ['expires_at' => now()->addDays(5)->toIso8601String(), 'access_expires_at' => now()->addDays(40)->toIso8601String()]);
        $this->ads($this->b, 'linkedin', ['access_token' => 'x', 'refresh_token' => 'y'], ['expires_at' => now()->addDays(200)->toIso8601String()]);

        $this->artisan('leadflow:watch-connections')->expectsOutputToContain('1 ending soon')->assertSuccessful();

        $this->assertSame(1, $this->expiryAlerts($this->a));
        $this->assertSame(0, $this->expiryAlerts($this->b));

        // Once a day, not once per run.
        $this->artisan('leadflow:watch-connections')->assertSuccessful();
        $this->assertSame(1, $this->expiryAlerts($this->a));
    }

    public function test_removing_an_approved_google_ads_connection_hands_the_grant_back_and_clears_its_flags(): void
    {
        $this->ads($this->a, 'google_ads', ['access_token' => 'tok-a', 'refresh_token' => 'ref-secret-g'], ['expires_at' => now()->addDays(2)->toIso8601String(), 'needs_reconnect' => true]);
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response('', 200)]);

        $res = $this->actingAs($this->a['admin'])->deleteJson('/api/v1/ad-connections/google_ads')->assertOk();

        $this->assertSame(AdOAuth::REVOKED, $res->json('data.revoke'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth2.googleapis.com/revoke') && $r['token'] === 'ref-secret-g');

        $stored = AdConnection::withoutGlobalScopes()->where('platform', 'google_ads')->firstOrFail();
        $this->assertFalse($stored->is_active);
        $this->assertNull($stored->credentials);
        $this->assertArrayNotHasKey('expires_at', $stored->config);
        $this->assertArrayNotHasKey('needs_reconnect', $stored->config);
        $this->assertStringNotContainsString('ref-secret-g', json_encode($res->json()));
    }

    public function test_a_platform_that_documents_no_revoke_is_not_called_and_says_unsupported(): void
    {
        $this->ads($this->a, 'snapchat', ['access_token' => 'tok-s', 'refresh_token' => 'ref-s']);

        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/ad-connections/snapchat')->assertOk()->assertJsonPath('data.revoke', AdOAuth::REVOKE_UNSUPPORTED);

        Http::assertNothingSent();
    }

    public function test_a_pasted_token_is_dropped_but_never_revoked_and_a_failed_revoke_still_disconnects(): void
    {
        app(TenantContext::class)->withTenant($this->a['tenant'], fn () => AdConnection::create([
            'platform' => 'meta', 'credentials' => ['access_token' => 'pasted'], 'config' => [], 'mode' => 'live', 'is_active' => true,
        ]));

        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/ad-connections/meta')->assertOk()->assertJsonPath('data.revoke', AdOAuth::REVOKE_NOT_OURS);
        Http::assertNothingSent();

        $this->ads($this->a, 'google_ads', ['refresh_token' => 'r']);
        Http::fake(['oauth2.googleapis.com/revoke' => Http::response('no', 503)]);
        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/ad-connections/google_ads')->assertOk()->assertJsonPath('data.revoke', AdOAuth::REVOKE_FAILED);
        $this->assertFalse(AdConnection::withoutGlobalScopes()->where('platform', 'google_ads')->firstOrFail()->is_active);
    }

    public function test_one_tenant_cannot_remove_anothers_connection(): void
    {
        $this->ads($this->b, 'google_ads', ['refresh_token' => 'r-b']);
        Http::fake();

        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/ad-connections/google_ads')->assertOk();

        $this->assertTrue(AdConnection::withoutGlobalScopes()->where('platform', 'google_ads')->firstOrFail()->is_active);
        Http::assertNothingSent();
    }

    public function test_the_snapchat_token_cache_is_forgotten_without_a_class_error(): void
    {
        $c = $this->ads($this->a, 'snapchat', ['access_token' => 'x', 'refresh_token' => 'r']);
        Cache::put('ad-token:'.$c->id.':'.md5('r'), 'cached', 60);

        app(AdOAuth::class)->forgetToken($c);

        $this->assertNull(Cache::get('ad-token:'.$c->id.':'.md5('r')));
    }
}
