<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformSettings;
use App\Jobs\SyncAdConnection;
use App\Models\AdConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Connecting an ad account by approval: tokens are stored for the right company only, the platform's secret never. */
class AdAccountApprovalTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Approve Co');
        Bus::fake([SyncAdConnection::class]);
        config(['integrations.snapchat.client_id' => 'app-id', 'integrations.snapchat.client_secret' => 'app-secret']);
    }

    private function state(): string
    {
        $url = $this->actingAs($this->t['admin'])->postJson('/api/v1/ad-connections/snapchat/authorize')->assertOk()->json('data.url');
        $this->assertStringStartsWith('https://accounts.snapchat.com/', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        app('auth')->forgetGuards();

        return $query['state'];
    }

    private function back(string $state, string $platform = 'snapchat')
    {
        return $this->get("/api/v1/oauth/ads/{$platform}/callback?code=abc&state=".urlencode($state));
    }

    private function connections()
    {
        return AdConnection::withoutGlobalScopes();
    }

    public function test_approval_connects_that_company_without_copying_the_apps_secret(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'short', 'refresh_token' => 'long'])]);

        $this->back($this->state())->assertRedirectContains('ads=connected');

        $connection = $this->connections()->sole();
        $this->assertSame($this->t['tenant']->id, $connection->tenant_id);
        $this->assertEquals(['access_token' => 'short', 'refresh_token' => 'long'], $connection->credentials);
        $this->assertSame('app-secret', $connection->credential('client_secret'), 'read from the environment when needed');
    }

    public function test_the_permissions_the_platform_says_were_granted_are_kept_as_names_beside_the_connection_never_in_its_credentials(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'short', 'refresh_token' => 'long', 'scope' => 'snapchat-marketing-api'])]);

        $this->back($this->state())->assertRedirectContains('ads=connected');

        $connection = $this->connections()->sole();
        $this->assertSame(['snapchat-marketing-api'], $connection->config['granted_scopes']);
        $this->assertEquals(['access_token' => 'short', 'refresh_token' => 'long'], $connection->credentials);
    }

    public function test_a_platform_that_says_nothing_about_scopes_leaves_the_grant_unknown(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'short', 'refresh_token' => 'long'])]);

        $this->back($this->state())->assertRedirectContains('ads=connected');

        $this->assertArrayNotHasKey('granted_scopes', $this->connections()->sole()->config);
    }

    public function test_approving_again_replaces_the_earlier_grant(): void
    {
        // One fake with two answers in order: a second Http::fake would not replace the first, whose pattern still matches.
        Http::fake(['*' => Http::sequence()
            ->push(['access_token' => 'short', 'refresh_token' => 'long', 'scope' => 'other'])
            ->push(['access_token' => 'short2', 'refresh_token' => 'long2', 'scope' => 'snapchat-marketing-api'])]);
        $this->back($this->state())->assertRedirectContains('ads=connected');
        $this->assertSame(['other'], $this->connections()->sole()->config['granted_scopes']);

        $this->back($this->state())->assertRedirectContains('ads=connected');
        $this->assertSame(['snapchat-marketing-api'], $this->connections()->sole()->config['granted_scopes']);
    }

    public function test_the_platforms_keys_come_from_the_console_and_the_accounts_are_read_right_after_approval(): void
    {
        config(['integrations.snapchat.client_id' => null, 'integrations.snapchat.client_secret' => null]);
        app(PlatformSettings::class)->put('snapchat.client_id', 'console-id', null);
        app(PlatformSettings::class)->put('snapchat.client_secret', 'console-secret', null);
        app(PlatformSettings::class)->apply();
        Http::fake(['*' => Http::response(['access_token' => 'short', 'refresh_token' => 'long'])]);

        $this->back($this->state())->assertRedirectContains('ads=connected');

        Http::assertSent(fn ($request) => str_contains($request->body(), 'client_id=console-id'));
        Bus::assertDispatched(SyncAdConnection::class);
    }

    public function test_a_state_works_once_and_only_for_its_own_platform(): void
    {
        config(['integrations.linkedin.client_id' => 'x', 'integrations.linkedin.client_secret' => 'y']);
        Http::fake(['*' => Http::response(['access_token' => 'short', 'refresh_token' => 'long'])]);
        $state = $this->state();

        $this->back($state, 'linkedin')->assertRedirectContains('ads=invalid_state');
        $this->back('made-up')->assertRedirectContains('ads=invalid_state');
        $this->back($state)->assertRedirectContains('ads=connected');
        $this->back($state)->assertRedirectContains('ads=invalid_state');
    }

    public function test_a_refused_exchange_stores_nothing(): void
    {
        Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->back($this->state())->assertRedirectContains('ads=exchange_failed');
        $this->assertSame(0, $this->connections()->count());
    }

    public function test_without_the_platforms_app_it_is_not_offered_and_a_rep_cannot_start_it(): void
    {
        config(['integrations.snapchat.client_secret' => null]);

        $this->actingAs($this->t['admin'])->getJson('/api/v1/ad-connections/snapchat')->assertJsonPath('data.connection.oauth.available', false);
        $this->actingAs($this->t['admin'])->postJson('/api/v1/ad-connections/snapchat/authorize')->assertStatus(503);
        $this->actingAs($this->makeUser($this->t['tenant']))->postJson('/api/v1/ad-connections/snapchat/authorize')->assertForbidden();
    }

    public function test_the_return_tells_a_cancelled_screen_from_a_refusal_and_from_no_code(): void
    {
        // A state is single-use, so each return carries a fresh one.
        $go = fn (string $query) => $this->get('/api/v1/oauth/ads/snapchat/callback?state='.urlencode($this->state()).'&'.$query);

        $go('error=access_denied')->assertRedirectContains('ads=declined');
        $go('error=invalid_scope')->assertRedirectContains('ads=refused');
        $go('')->assertRedirectContains('ads=no_code');
        $this->assertSame(0, $this->connections()->count(), 'none of these connects anything');
    }
}
