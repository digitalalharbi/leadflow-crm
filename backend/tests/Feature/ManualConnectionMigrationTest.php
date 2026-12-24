<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdPlatformRegistry;
use App\Domain\Campaigns\Contracts\AdPlatformAdapter;
use App\Domain\Platform\ManualConnectionMigration;
use App\Enums\IntegrationProvider;
use App\Jobs\MigrateManualConnection;
use App\Jobs\SyncAdConnection;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Models\AuditLog;
use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/** A hand-typed connection moves to an approval only after the approval is shown to lose nothing. */
class ManualConnectionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Alpha Realty');
        $this->other = $this->provisionTenant('Beta Realty');
        config(['integrations.tiktok.app_id' => 'APP-ID', 'integrations.tiktok.app_secret' => 'APP-SECRET']);
    }

    private function legacy(array $tenant, array $held = ['700']): void
    {
        $this->asTenant($tenant['tenant'], function () use ($held) {
            AdConnection::create([
                'platform' => 'tiktok', 'credentials' => ['access_token' => 'OLD-SECRET-TOKEN', 'advertiser_id' => 'adv'],
                'config' => ['account_ids' => $held], 'mode' => 'live', 'is_active' => true,
            ]);
            foreach ($held as $id) {
                AdAccount::create(['platform' => 'tiktok', 'external_id' => $id, 'name' => 'Account '.$id]);
            }
        });
    }

    private function approvalAnswers(array $accounts): void
    {
        $adapter = Mockery::mock(AdPlatformAdapter::class);
        $adapter->shouldReceive('accounts')->andReturn(array_map(fn ($id) => ['external_id' => $id, 'name' => 'A', 'currency' => 'SAR', 'status' => 'active'], $accounts));
        $registry = Mockery::mock(AdPlatformRegistry::class);
        $registry->shouldReceive('get')->andReturn($adapter);
        $this->app->instance(AdPlatformRegistry::class, $registry);
    }

    private function approve(array $tenant): void
    {
        Bus::fake([MigrateManualConnection::class, SyncAdConnection::class]);
        Http::fake(['*' => Http::response(['data' => ['access_token' => 'NEW-APPROVED-TOKEN', 'refresh_token' => 'NEW-REFRESH']])]);
        $url = $this->actingAs($tenant['admin'])->postJson('/api/v1/ad-connections/tiktok/authorize')->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        app('auth')->forgetGuards();
        $this->get('/api/v1/oauth/ads/tiktok/callback?auth_code=abc&code=abc&state='.urlencode($query['state']));
    }

    private function mine(array $tenant): ?AdConnection
    {
        return $this->asTenant($tenant['tenant'], fn () => AdConnection::query()->where('platform', 'tiktok')->first());
    }

    public function test_approving_a_hand_typed_connection_keeps_the_old_keys_until_it_is_verified(): void
    {
        $this->legacy($this->t);
        $this->approve($this->t);

        $c = $this->mine($this->t);
        $this->assertSame('verifying', $c->migration_state);
        $this->assertSame('OLD-SECRET-TOKEN', $c->credential('access_token'));
        $this->assertNotSame('oauth', $c->setting('via'));
        Bus::assertDispatched(MigrateManualConnection::class);
        Bus::assertNotDispatched(SyncAdConnection::class);
    }

    public function test_a_clean_check_promotes_the_approval_clears_the_old_secret_and_audits_key_names_only(): void
    {
        $this->legacy($this->t, ['700', '701']);
        $this->approve($this->t);
        $this->approvalAnswers(['700', '701', '702']);

        $result = $this->asTenant($this->t['tenant'], fn () => app(ManualConnectionMigration::class)->run('tiktok'));

        $this->assertSame('done', $result);
        $c = $this->mine($this->t);
        $this->assertSame('oauth', $c->setting('via'));
        $this->assertSame('NEW-APPROVED-TOKEN', $c->credential('access_token'));
        $this->assertNull($c->credential('advertiser_id'));
        $this->assertNull($c->pending_credentials);
        $this->assertSame('done', $c->migration_state);
        $this->assertSame(2, $this->asTenant($this->t['tenant'], fn () => AdAccount::query()->where('platform', 'tiktok')->count()), 'no account lost or doubled');

        $entry = AuditLog::query()->where('action', 'ad_connection.migrated')->latest('id')->first();
        $this->assertEqualsCanonicalizing(['access_token', 'advertiser_id'], $entry->changes['cleared_keys']);
        $this->assertStringNotContainsString('OLD-SECRET-TOKEN', json_encode($entry->changes));
        $this->assertStringNotContainsString('NEW-APPROVED-TOKEN', json_encode($entry->changes));
    }

    public function test_an_approval_that_would_lose_an_account_leaves_the_old_connection_working(): void
    {
        $this->legacy($this->t, ['700', '701']);
        $this->approve($this->t);
        $this->approvalAnswers(['700']);

        $result = $this->asTenant($this->t['tenant'], fn () => app(ManualConnectionMigration::class)->run('tiktok'));

        $this->assertSame('failed', $result);
        $c = $this->mine($this->t);
        $this->assertSame('OLD-SECRET-TOKEN', $c->credential('access_token'));
        $this->assertSame('accounts_lost', $c->migration_note);
        $this->assertNull($c->pending_credentials);
        $this->assertTrue($c->is_active);
    }

    public function test_a_repeated_account_in_the_approvals_list_stops_the_move(): void
    {
        $this->legacy($this->t);
        $this->approve($this->t);
        $this->approvalAnswers(['700', '700']);

        $this->assertSame('failed', $this->asTenant($this->t['tenant'], fn () => app(ManualConnectionMigration::class)->run('tiktok')));
        $this->assertSame('duplicate_accounts', $this->mine($this->t)->migration_note);
        $this->assertSame('OLD-SECRET-TOKEN', $this->mine($this->t)->credential('access_token'));
    }

    public function test_an_unreadable_approval_stops_the_move_and_the_status_never_shows_a_secret(): void
    {
        $this->legacy($this->t);
        $this->approve($this->t);
        $adapter = Mockery::mock(AdPlatformAdapter::class);
        $adapter->shouldReceive('accounts')->andThrow(new \RuntimeException('boom'));
        $registry = Mockery::mock(AdPlatformRegistry::class);
        $registry->shouldReceive('get')->andReturn($adapter);
        $this->app->instance(AdPlatformRegistry::class, $registry);

        $this->assertSame('failed', $this->asTenant($this->t['tenant'], fn () => app(ManualConnectionMigration::class)->run('tiktok')));

        $this->app->forgetInstance(AdPlatformRegistry::class);
        $this->app->bind(AdPlatformRegistry::class, fn () => new AdPlatformRegistry);

        $body = $this->actingAs($this->t['admin'])->getJson('/api/v1/ad-connections/tiktok')->assertOk()->json('data.connection');
        $this->assertSame('read_failed', $body['migration']['note']);
        $this->assertStringNotContainsString('OLD-SECRET-TOKEN', json_encode($body));
        $this->assertStringNotContainsString('NEW-APPROVED-TOKEN', json_encode($body));
    }

    /** The isolation test of this change: one workspace's check never reads or moves another's connection. */
    public function test_one_workspaces_migration_never_touches_another_workspaces_connection(): void
    {
        $this->legacy($this->t);
        $this->legacy($this->other, ['900']);
        $this->approve($this->t);
        $this->approvalAnswers(['700']);

        $this->asTenant($this->t['tenant'], fn () => app(ManualConnectionMigration::class)->run('tiktok'));

        $theirs = $this->mine($this->other);
        $this->assertNull($theirs->migration_state);
        $this->assertSame('OLD-SECRET-TOKEN', $theirs->credential('access_token'));
        $this->assertSame('oauth', $this->mine($this->t)->setting('via'));
        $this->assertSame(['900'], $this->asTenant($this->other['tenant'], fn () => AdAccount::query()->pluck('external_id')->all()));

        // Nobody else can ask for the other workspace's check by forging its state either.
        $forged = Crypt::encryptString(json_encode(['tenant' => $this->other['tenant']->id, 'user' => $this->t['admin']->id, 'p' => 'ads:tiktok', 'issued' => now()->timestamp, 'nonce' => Str::random(24)]));
        $this->get('/api/v1/oauth/ads/tiktok/callback?code=abc&auth_code=abc&state='.urlencode($forged))->assertRedirectContains('invalid_state');
    }

    public function test_a_connection_made_by_approval_from_the_start_is_not_held_back(): void
    {
        Bus::fake([MigrateManualConnection::class, SyncAdConnection::class]);
        $this->approve($this->t);

        $c = $this->mine($this->t);
        $this->assertSame('oauth', $c->setting('via'));
        $this->assertNull($c->migration_state);
    }

    private function sharedGmail(array $tenant): void
    {
        $this->asTenant($tenant['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Gmail, 'name' => 'Gmail', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'a', 'refresh_token' => 'r'], 'config' => ['address' => 'sales@alpha.test'],
        ]));
    }

    public function test_the_server_password_is_kept_until_the_workspaces_own_mailbox_can_send(): void
    {
        $this->legacySmtp($this->t['tenant']);

        $this->actingAs($this->t['admin'])->deleteJson('/api/v1/integrations/email/password')->assertStatus(422);
        $this->assertTrue($this->asTenant($this->t['tenant'], fn () => filled(Integration::where('provider', IntegrationProvider::Email)->first()->credentials['password'] ?? null)));
    }

    public function test_a_connected_mailbox_retires_the_server_password_and_the_trail_names_only_the_key(): void
    {
        $this->legacySmtp($this->t['tenant'], [], 'SMTP-SECRET-VALUE');
        $this->legacySmtp($this->other['tenant'], [], 'OTHER-SMTP-SECRET');
        $this->sharedGmail($this->t);

        $this->actingAs($this->t['admin'])->deleteJson('/api/v1/integrations/email/password')->assertOk()->assertJsonPath('data.has_password', false);

        $mine = $this->asTenant($this->t['tenant'], fn () => Integration::where('provider', IntegrationProvider::Email)->first());
        $this->assertEmpty($mine->credentials['password'] ?? null);
        $theirs = $this->asTenant($this->other['tenant'], fn () => Integration::where('provider', IntegrationProvider::Email)->first());
        $this->assertSame('OTHER-SMTP-SECRET', $theirs->credentials['password']);

        $entry = AuditLog::query()->where('action', 'integration.email_password_retired')->latest('id')->first();
        $this->assertSame(['password'], $entry->changes['cleared_keys']);
        $this->assertStringNotContainsString('SMTP-SECRET-VALUE', json_encode($entry->changes));
    }
}
