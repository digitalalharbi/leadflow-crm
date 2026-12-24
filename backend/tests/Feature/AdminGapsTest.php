<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdOAuth;
use App\Domain\Campaigns\AdPlatformRegistry;
use App\Domain\Campaigns\Contracts\AdPlatformAdapter;
use App\Domain\Conversions\ConversionCredentials;
use App\Domain\Conversions\ExporterRegistry;
use App\Domain\Platform\ManualConnectionMigration;
use App\Domain\Platform\PlatformSettings;
use App\Domain\Tracking\Destinations\DestinationCredentials;
use App\Jobs\MigrateManualConnection;
use App\Jobs\SyncAdConnection;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Models\TenantSetting;
use App\Models\TrackingDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The admin console is the one place that holds a provider's app keys: X joins the others, a workspace never types an
 * app key, and the secrets a workspace already approved are never asked for twice.
 */
class AdminGapsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->a = $this->provisionTenant('Alpha Realty');
        $this->b = $this->provisionTenant('Beta Realty');
        $this->owner = $this->makePlatformOwner();
        config(['integrations.app_url' => 'https://crm.example.test']);
    }

    private function consoleKeys(): void
    {
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['x.consumer_key' => 'CONSUMER-KEY-ABCD1234', 'x.consumer_secret' => 'CONSUMER-SECRET-ZZ99']])->assertOk();
    }

    public function test_x_keys_live_in_the_console_and_never_come_back_after_saving(): void
    {
        $this->consoleKeys();

        $saved = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk();
        foreach (['CONSUMER-KEY-ABCD1234', 'CONSUMER-SECRET-ZZ99'] as $leak) {
            $this->assertStringNotContainsString($leak, $saved->getContent());
        }

        $x = collect($saved->json('data.providers'))->firstWhere('provider', 'x');
        // X's own Ads API access review is the owner's word: keys alone are not "ready".
        $this->assertSame('AWAITING_PROVIDER_APPROVAL', $x['status']);
        $this->assertSame('••••1234', collect($x['keys'])->firstWhere('key', 'x.consumer_key')['mask']);
        $this->assertContains('https://crm.example.test/api/v1/oauth/ads/x/callback', $x['addresses']['redirect']);

        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['x.review_status' => 'approved']])->assertOk();
        $this->assertSame('READY_TO_CONNECT', collect($this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->json('data.providers'))->firstWhere('provider', 'x')['status']);
    }

    public function test_no_workspace_route_accepts_app_keys_smtp_or_ai_keys(): void
    {
        $admin = $this->a['admin'];

        // The console's own routes answer a workspace with 404.
        $this->actingAs($admin)->patchJson('/api/v1/super-admin/settings', ['values' => ['x.consumer_key' => 'a', 'ai.anthropic_key' => 'b', 'mail.smtp_password' => 'c']])->assertNotFound();

        // A new X connection cannot be typed: the platform's app is the owner's, a workspace approves.
        $this->actingAs($admin)->putJson('/api/v1/ad-connections/x', ['credentials' => ['consumer_key' => 'k', 'consumer_secret' => 's', 'access_token' => 't', 'access_token_secret' => 'ts']])
            ->assertUnprocessable()->assertJsonValidationErrors('credentials');
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => AdConnection::query()->where('platform', 'x')->count()));

        // The same for the lead-source card of every approval-only provider, and for a new mail password.
        $this->actingAs($admin)->postJson('/api/v1/integrations', ['provider' => 'x', 'name' => 'X', 'credentials' => ['consumer_key' => 'k']])->assertUnprocessable();
        $this->actingAs($admin)->patchJson('/api/v1/integrations/email', ['password' => 'a-new-smtp-password'])->assertUnprocessable();

        // There is no route that stores an AI key for a workspace: the settings it has are written through, and nothing is kept.
        $this->actingAs($admin)->patchJson('/api/v1/settings', ['ai_api_key' => 'sk-attempt', 'ai_verified_at' => now()->toIso8601String()]);
        $held = $this->asTenant($this->a['tenant'], fn () => TenantSetting::query()->first());
        $this->assertNull($held?->ai_api_key);
    }

    public function test_a_workspace_approves_x_through_the_three_legged_flow_and_keeps_only_its_own_tokens(): void
    {
        $this->consoleKeys();
        Bus::fake([MigrateManualConnection::class, SyncAdConnection::class]);
        Http::fake([
            'api.x.com/oauth/request_token' => Http::response('oauth_token=REQ-TOKEN&oauth_token_secret=REQ-SECRET&oauth_callback_confirmed=true'),
            'api.x.com/oauth/access_token' => Http::response('oauth_token=ACCESS-TOKEN-A&oauth_token_secret=ACCESS-SECRET-A&user_id=1'),
        ]);

        $url = $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/x/authorize')->assertOk()->json('data.url');
        $this->assertStringStartsWith('https://api.x.com/oauth/authorize?oauth_token=REQ-TOKEN', $url);

        // The first call is signed with the platform's consumer key and carries the callback, and the secret never travels in it.
        Http::assertSent(fn ($r) => str_contains((string) $r->url(), 'request_token')
            && str_contains($r->header('Authorization')[0], 'oauth_consumer_key="CONSUMER-KEY-ABCD1234"')
            && str_contains($r->header('Authorization')[0], 'oauth_callback=')
            && ! str_contains($r->header('Authorization')[0], 'CONSUMER-SECRET'));

        app('auth')->forgetGuards();
        $this->get('/api/v1/oauth/ads/x/callback?oauth_token=REQ-TOKEN&oauth_verifier=VERIFIER')->assertRedirect();

        $mine = $this->asTenant($this->a['tenant'], fn () => AdConnection::query()->where('platform', 'x')->first());
        $this->assertSame('oauth', $mine->setting('via'));
        $this->assertSame('ACCESS-TOKEN-A', $mine->credential('access_token'));
        // The app's keys are read from the console at use, never copied into the workspace's row.
        $this->assertSame(['access_token', 'access_token_secret'], array_keys((array) $mine->credentials));
        $this->assertSame('CONSUMER-KEY-ABCD1234', $mine->credential('consumer_key'));
        Bus::assertDispatched(SyncAdConnection::class);

        // The other workspace sees nothing of it.
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => AdConnection::query()->where('platform', 'x')->count()));

        // The callback is single use, and an unknown token is refused.
        $this->get('/api/v1/oauth/ads/x/callback?oauth_token=REQ-TOKEN&oauth_verifier=VERIFIER')->assertRedirect()->assertRedirectContains('ads=invalid_state');
        $this->get('/api/v1/oauth/ads/x/callback?oauth_token=UNKNOWN&oauth_verifier=V')->assertRedirectContains('ads=invalid_state');
    }

    public function test_a_declined_x_approval_changes_nothing(): void
    {
        $this->consoleKeys();
        Http::fake(['api.x.com/oauth/request_token' => Http::response('oauth_token=REQ2&oauth_token_secret=S2&oauth_callback_confirmed=true')]);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/x/authorize')->assertOk();
        app('auth')->forgetGuards();

        $this->get('/api/v1/oauth/ads/x/callback?oauth_token=REQ2&denied=REQ2')->assertRedirectContains('ads=declined');
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => AdConnection::query()->where('platform', 'x')->count()));
    }

    public function test_without_console_keys_x_cannot_start_and_says_so(): void
    {
        Http::fake();
        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/x/authorize')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_a_working_manual_x_connection_keeps_working_until_the_approval_is_proven(): void
    {
        $this->consoleKeys();
        $this->asTenant($this->a['tenant'], fn () => AdConnection::create([
            'platform' => 'x', 'credentials' => ['consumer_key' => 'OLD-CK', 'consumer_secret' => 'OLD-CS', 'access_token' => 'OLD-AT', 'access_token_secret' => 'OLD-ATS'],
            'config' => [], 'mode' => 'live', 'is_active' => true,
        ]));

        // The old connection may still be edited (it is not cut by the rule) but nothing new may be typed on another workspace.
        $this->actingAs($this->b['admin'])->putJson('/api/v1/ad-connections/x', ['credentials' => ['consumer_key' => 'k']])->assertUnprocessable();

        Bus::fake([MigrateManualConnection::class, SyncAdConnection::class]);
        Http::fake([
            'api.x.com/oauth/request_token' => Http::response('oauth_token=REQ3&oauth_token_secret=S3&oauth_callback_confirmed=true'),
            'api.x.com/oauth/access_token' => Http::response('oauth_token=NEW-AT&oauth_token_secret=NEW-ATS'),
        ]);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/x/authorize')->assertOk();
        app('auth')->forgetGuards();
        $this->get('/api/v1/oauth/ads/x/callback?oauth_token=REQ3&oauth_verifier=V')->assertRedirect();

        $held = $this->asTenant($this->a['tenant'], fn () => AdConnection::query()->where('platform', 'x')->first());
        // The old keys are untouched and the new tokens wait; the verification job (not this request) decides.
        $this->assertSame('OLD-AT', $held->credential('access_token'));
        $this->assertSame('verifying', $held->migration_state);
        $this->assertNotEmpty($held->pending_credentials);
        Bus::assertDispatched(MigrateManualConnection::class);
        Bus::assertNotDispatched(SyncAdConnection::class);
    }

    public function test_x_conversions_read_the_platform_app_through_the_approval(): void
    {
        $this->consoleKeys();
        $this->asTenant($this->a['tenant'], fn () => AdConnection::create([
            'platform' => 'x', 'credentials' => ['access_token' => 'AT', 'access_token_secret' => 'ATS'],
            'config' => ['via' => 'oauth', 'pixel_id' => 'abc123'], 'mode' => 'live', 'is_active' => true,
        ]));

        $credentials = $this->asTenant($this->a['tenant'], fn () => ConversionCredentials::for('x'));

        $this->assertSame('CONSUMER-KEY-ABCD1234', $credentials['consumer_key']);
        $this->assertSame('CONSUMER-SECRET-ZZ99', $credentials['consumer_secret']);
        $this->assertSame('ATS', $credentials['access_token_secret']);
        $this->assertTrue(app(ExporterRegistry::class)->get('x')->isConfigured($credentials + ['pixel_id' => 'abc123']));
    }

    public function test_a_meta_destination_needs_no_second_entry_of_the_token_the_workspace_approved(): void
    {
        $this->asTenant($this->a['tenant'], fn () => AdConnection::create([
            'platform' => 'meta', 'credentials' => ['access_token' => 'APPROVED-META-TOKEN'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true,
        ]));

        $created = $this->actingAs($this->a['admin'])->postJson('/api/v1/tracking/destinations', [
            'kind' => 'meta', 'name' => 'Pixel', 'config' => ['pixel_id' => '1234567890'],
        ])->assertCreated();
        $this->assertSame('ready', $created->json('data.destination.readiness'));
        $this->assertSame(['access_token'], $created->json('data.destination.credentials_derived'));
        $this->assertSame([], $created->json('data.destination.credentials_set'));
        $this->assertStringNotContainsString('APPROVED-META-TOKEN', $created->getContent());

        // The send uses the approval's token.
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $destination = $this->asTenant($this->a['tenant'], fn () => TrackingDestination::query()->firstOrFail());
        $this->assertSame('APPROVED-META-TOKEN', DestinationCredentials::effective($destination, true)['access_token']);
    }

    public function test_a_destination_never_borrows_another_workspaces_approval_and_its_own_entry_wins(): void
    {
        // Only workspace B approved Meta.
        $this->asTenant($this->b['tenant'], fn () => AdConnection::create([
            'platform' => 'meta', 'credentials' => ['access_token' => 'B-ONLY-TOKEN'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true,
        ]));

        $created = $this->actingAs($this->a['admin'])->postJson('/api/v1/tracking/destinations', [
            'kind' => 'meta', 'name' => 'Pixel', 'config' => ['pixel_id' => '1234567890'],
        ])->assertCreated();
        $this->assertSame('browser_only', $created->json('data.destination.readiness'));
        $this->assertSame([], $created->json('data.destination.credentials_derived'));

        $destination = $this->asTenant($this->a['tenant'], fn () => TrackingDestination::query()->firstOrFail());
        $this->assertArrayNotHasKey('access_token', DestinationCredentials::effective($destination, true));

        // A token typed on the destination itself is the workspace's explicit choice and is the one used.
        $this->actingAs($this->a['admin'])->patchJson('/api/v1/tracking/destinations/'.$destination->uuid, ['credentials' => ['access_token' => 'OWN-TOKEN']])->assertOk();
        $this->assertSame('OWN-TOKEN', DestinationCredentials::effective($destination->refresh(), true)['access_token']);
    }

    public function test_the_platform_ai_is_closed_by_default_and_the_board_says_so_without_the_key(): void
    {
        config(['services.anthropic.key' => 'sk-secret-from-env', 'services.anthropic.enabled' => false]);

        $apps = $this->actingAs($this->owner)->getJson('/api/v1/super-admin/oauth-apps')->assertOk();
        $this->assertStringNotContainsString('sk-secret-from-env', $apps->getContent());
        $ai = collect($apps->json('data.services'))->firstWhere('service', 'ai');
        $this->assertSame('CLOSED', $ai['status']);

        $workspace = $this->actingAs($this->a['admin'])->getJson('/api/v1/readiness')->assertOk();
        $this->assertStringNotContainsString('sk-secret-from-env', $workspace->getContent());
        $this->assertSame('CLOSED', collect($workspace->json('data.providers'))->firstWhere('provider', 'ai')['status']);
    }

    public function test_x_is_a_known_approval_provider_in_the_oauth_helper(): void
    {
        $this->assertTrue(AdOAuth::supports('x'));
        $this->assertFalse(app(AdOAuth::class)->available('x'));
        $this->consoleKeys();
        app(PlatformSettings::class)->apply();
        $this->assertTrue(app(AdOAuth::class)->available('x'));
    }

    public function test_the_manual_x_connection_is_replaced_only_after_the_approval_lists_every_account_it_held(): void
    {
        $this->consoleKeys();
        $held = $this->asTenant($this->a['tenant'], function () {
            AdAccount::create(['platform' => 'x', 'external_id' => 'acc1', 'name' => 'A']);

            return AdConnection::create([
                'platform' => 'x', 'credentials' => ['consumer_key' => 'OLD-CK', 'consumer_secret' => 'OLD-CS', 'access_token' => 'OLD-AT', 'access_token_secret' => 'OLD-ATS'],
                'config' => [], 'mode' => 'live', 'is_active' => true,
            ]);
        });
        $store = fn () => $this->asTenant($this->a['tenant'], fn () => app(AdOAuth::class)->store('x', ['access_token' => 'NEW-AT', 'access_token_secret' => 'NEW-ATS']));
        $run = fn () => $this->asTenant($this->a['tenant'], fn () => app(ManualConnectionMigration::class)->run('x'));
        $answers = function (array $ids) {
            $adapter = \Mockery::mock(AdPlatformAdapter::class);
            $adapter->shouldReceive('accounts')->andReturn(array_map(fn ($id) => ['external_id' => $id, 'name' => 'A', 'currency' => 'SAR', 'status' => 'active'], $ids));
            $registry = \Mockery::mock(AdPlatformRegistry::class);
            $registry->shouldReceive('get')->andReturn($adapter);
            $this->app->instance(AdPlatformRegistry::class, $registry);
        };

        // An approval that loses an account never replaces the old keys.
        $store();
        $answers(['other']);
        $this->assertSame('failed', $run());
        $kept = $this->asTenant($this->a['tenant'], fn () => $held->fresh());
        $this->assertSame('OLD-AT', $kept->credential('access_token'));
        $this->assertSame('OLD-CK', $kept->credential('consumer_key'));
        $this->assertSame('accounts_lost', $kept->migration_state === 'failed' ? $kept->migration_note : null);

        // One that lists them all replaces them; the old app keys are gone and the platform's are read instead.
        $store();
        $answers(['acc1']);
        $this->assertSame('done', $run());
        $moved = $this->asTenant($this->a['tenant'], fn () => $held->fresh());
        $this->assertSame(['access_token', 'access_token_secret'], array_keys((array) $moved->credentials));
        $this->assertSame('CONSUMER-KEY-ABCD1234', $moved->credential('consumer_key'));
        $this->assertSame('oauth', $moved->setting('via'));
    }
}
