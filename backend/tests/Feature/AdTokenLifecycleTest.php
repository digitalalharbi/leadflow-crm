<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdOAuth;
use App\Models\AdConnection;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Approved ad accounts renew their own tokens ahead of time; a refused refresh says "reconnect"; workspaces never mix. */
class AdTokenLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->a = $this->provisionTenant('Alpha Ads');
        $this->b = $this->provisionTenant('Beta Ads');
        config([
            'integrations.snapchat.client_id' => 'snap-app', 'integrations.snapchat.client_secret' => 'snap-secret',
            'integrations.linkedin.client_id' => 'li-app', 'integrations.linkedin.client_secret' => 'li-secret',
        ]);
    }

    private function connect(array $tenant, string $platform, array $credentials, array $config = []): AdConnection
    {
        return app(TenantContext::class)->withTenant($tenant['tenant'], fn () => AdConnection::create([
            'platform' => $platform, 'credentials' => $credentials, 'config' => ['via' => 'oauth'] + $config, 'mode' => 'live', 'is_active' => true,
        ]));
    }

    private function stored(AdConnection $c): AdConnection
    {
        return AdConnection::withoutGlobalScopes()->findOrFail($c->id);
    }

    public function test_an_access_token_about_to_end_is_renewed_and_a_rotated_refresh_token_replaces_the_old_one(): void
    {
        $c = $this->connect($this->a, 'snapchat', ['access_token' => 'old', 'refresh_token' => 'r1'], ['access_expires_at' => now()->addMinutes(2)->toIso8601String()]);
        Http::fake(['accounts.snapchat.com/*' => Http::response(['access_token' => 'new-token-value', 'refresh_token' => 'r2', 'expires_in' => 3600])]);

        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();

        $c = $this->stored($c);
        $this->assertSame('new-token-value', $c->credential('access_token'));
        $this->assertSame('r2', $c->credential('refresh_token'));
        $this->assertTrue(now()->addMinutes(50)->lt($c->setting('access_expires_at')));
        Http::assertSent(fn ($r) => str_contains($r->body(), 'refresh_token=r1') && str_contains($r->body(), 'client_id=snap-app'));
        $raw = (string) DB::table('ad_connections')->where('id', $c->id)->value('credentials');
        $this->assertStringNotContainsString('new-token-value', $raw, 'encrypted at rest');
    }

    public function test_a_token_with_time_left_is_left_alone(): void
    {
        $this->connect($this->a, 'snapchat', ['access_token' => 'ok', 'refresh_token' => 'r1'], ['access_expires_at' => now()->addMinutes(40)->toIso8601String()]);
        Http::fake();

        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_linkedin_renews_a_week_before_its_sixty_days_end_and_tiktok_is_never_asked(): void
    {
        $li = $this->connect($this->a, 'linkedin', ['access_token' => 'old', 'refresh_token' => 'lr'], ['access_expires_at' => now()->addDays(3)->toIso8601String(), 'expires_at' => now()->addDays(200)->toIso8601String()]);
        $this->connect($this->a, 'tiktok', ['access_token' => 'tt']);
        Http::fake(['www.linkedin.com/*' => Http::response(['access_token' => 'li-new', 'expires_in' => 5184000])]);

        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();

        $this->assertSame('li-new', $this->stored($li)->credential('access_token'));
        $this->assertSame('lr', $this->stored($li)->credential('refresh_token'), 'kept when the platform sends no new one');
        Http::assertSentCount(1);
    }

    public function test_a_refused_refresh_flags_reconnect_once_and_is_not_repeated(): void
    {
        $c = $this->connect($this->a, 'snapchat', ['access_token' => 'old', 'refresh_token' => 'dead'], ['access_expires_at' => now()->subMinute()->toIso8601String()]);
        Http::fake(['accounts.snapchat.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();
        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertTrue($this->stored($c)->setting('needs_reconnect'));
        $this->actingAs($this->a['admin'])->getJson('/api/v1/ad-connections/snapchat')
            ->assertJsonPath('data.connection.reconnect.needed', true)
            ->assertJsonPath('data.connection.reconnect.reason', 'refused');
    }

    public function test_a_platform_that_is_only_down_flags_nothing(): void
    {
        $c = $this->connect($this->a, 'snapchat', ['access_token' => 'old', 'refresh_token' => 'r1'], ['access_expires_at' => now()->subMinute()->toIso8601String()]);
        Http::fake(['accounts.snapchat.com/*' => Http::response('', 503)]);

        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();

        $this->assertNull($this->stored($c)->setting('needs_reconnect'));
        $this->assertSame('refresh_unavailable', $this->stored($c)->last_error);
    }

    public function test_one_workspace_never_renews_or_reads_the_others_tokens(): void
    {
        $a = $this->connect($this->a, 'snapchat', ['access_token' => 'a-old', 'refresh_token' => 'a-refresh'], ['access_expires_at' => now()->subMinute()->toIso8601String()]);
        $b = $this->connect($this->b, 'snapchat', ['access_token' => 'b-tok', 'refresh_token' => 'b-refresh'], ['access_expires_at' => now()->addMinutes(50)->toIso8601String()]);
        Http::fake(['accounts.snapchat.com/*' => Http::response(['access_token' => 'a-new', 'expires_in' => 3600])]);

        $this->artisan('leadflow:refresh-ad-tokens')->assertSuccessful();

        $this->assertSame('a-new', $this->stored($a)->credential('access_token'));
        $this->assertSame('b-tok', $this->stored($b)->credential('access_token'));
        Http::assertNotSent(fn ($r) => str_contains($r->body(), 'b-refresh'));
        $this->actingAs($this->b['admin'])->getJson('/api/v1/ad-connections/snapchat')
            ->assertOk()->assertJsonPath('data.connection.reconnect.needed', false);
    }

    public function test_the_approval_records_when_each_token_ends(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'x', 'refresh_token' => 'y', 'expires_in' => 3600, 'refresh_token_expires_in' => 31536000])]);
        $oauth = app(AdOAuth::class);

        $tokens = $oauth->exchange('linkedin', 'code');
        $this->assertTrue(now()->addDays(300)->lt($tokens['expires_at']), 'the grant lasts as long as the refresh token');
        $this->assertTrue(now()->addMinutes(30)->lt($tokens['access_expires_at']));

        $snap = $oauth->exchange('snapchat', 'code');
        $this->assertArrayHasKey('access_expires_at', $snap);
        $this->assertArrayNotHasKey('expires_at', $snap);
    }
}
