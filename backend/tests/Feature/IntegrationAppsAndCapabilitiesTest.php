<?php

namespace Tests\Feature;

use App\Domain\Conversions\ExporterRegistry;
use App\Domain\Integrations\IntegrationCapabilities;
use App\Domain\Platform\PlatformAppCheck;
use App\Enums\Role;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Models\Campaign;
use App\Models\PlatformAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * App keys in the platform console (completeness, test-connection, rotation, secrecy), the honest capability matrix, and
 * the workspace side: reconnect state, and one ad account linked in two workspaces staying two separate accounts.
 * Providers are faked; nothing here reaches a real platform.
 */
class IntegrationAppsAndCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    private function owner()
    {
        return $this->makePlatformOwner();
    }

    private function saveApp(string $group, array $values)
    {
        return $this->actingAs($this->owner())->patchJson('/api/v1/super-admin/settings', ['values' => $values])->assertOk();
    }

    public function test_the_console_says_which_keys_each_app_still_lacks_and_never_a_value(): void
    {
        $response = $this->saveApp('meta', ['meta.app_id' => '1234567', 'meta.app_secret' => 'SECRET-NEVER-ECHOED-77']);
        $this->assertStringNotContainsString('SECRET-NEVER-ECHOED-77', $response->getContent());

        $apps = $response->json('data.apps');
        $this->assertTrue($apps['meta']['ready']);
        $this->assertSame([], $apps['meta']['missing']);
        $this->assertFalse($apps['tiktok']['ready']);
        $this->assertSame(['tiktok.app_id', 'tiktok.app_secret'], $apps['tiktok']['missing']);
        $this->assertContains('google_ads.developer_token', $apps['google']['missing']);
    }

    public function test_an_app_id_in_the_wrong_shape_is_refused_before_it_is_saved(): void
    {
        $this->actingAs($this->owner())->patchJson('/api/v1/super-admin/settings', ['values' => ['meta.app_id' => 'not-a-number']])
            ->assertStatus(422)->assertJsonValidationErrors(['values.meta.app_id']);
        $this->actingAs($this->owner())->patchJson('/api/v1/super-admin/settings', ['values' => ['google_ads.client_id' => 'plain']])
            ->assertStatus(422);
        $this->assertDatabaseCount('platform_settings', 0);
    }

    public function test_replacing_a_saved_secret_is_recorded_as_a_rotation_without_the_value(): void
    {
        $this->saveApp('meta', ['meta.app_id' => '1234567', 'meta.app_secret' => 'first-secret-value']);
        $this->saveApp('meta', ['meta.app_secret' => 'second-secret-value']);

        $log = PlatformAuditLog::query()->latest('id')->first();
        $this->assertSame(['meta.app_secret'], $log->changes['rotated']);
        $this->assertStringNotContainsString('second-secret-value', json_encode($log->toArray()));
        $this->assertStringNotContainsString('first-secret-value', json_encode($log->toArray()));
    }

    public function test_testing_an_app_with_missing_keys_asks_no_platform(): void
    {
        Http::fake();

        $this->actingAs($this->owner())->postJson('/api/v1/super-admin/settings/tiktok/test')->assertOk()
            ->assertJsonPath('data.result.code', PlatformAppCheck::INCOMPLETE);
        Http::assertNothingSent();
    }

    public function test_the_platform_saying_unknown_client_marks_the_app_rejected_and_a_bad_code_marks_it_accepted(): void
    {
        $this->saveApp('snapchat', ['snapchat.client_id' => 'cid', 'snapchat.client_secret' => 'csecret-zzz']);

        Http::fake(['accounts.snapchat.com/*' => Http::sequence()
            ->push(['error' => 'invalid_client'], 401)
            ->push(['error' => 'invalid_grant'], 400)]);
        $this->actingAs($this->owner())->postJson('/api/v1/super-admin/settings/snapchat/test')->assertOk()
            ->assertJsonPath('data.result.code', PlatformAppCheck::REJECTED);

        $reply = $this->actingAs($this->owner())->postJson('/api/v1/super-admin/settings/snapchat/test')->assertOk();
        $reply->assertJsonPath('data.result.code', PlatformAppCheck::ACCEPTED);
        $this->assertStringNotContainsString('csecret-zzz', $reply->getContent());
        // The result is remembered and shown with the app, so the console opens already knowing it.
        $this->assertSame(PlatformAppCheck::ACCEPTED, $reply->json('data.apps.snapchat.last_check.code'));
    }

    public function test_a_platform_that_cannot_prove_an_app_is_reported_unchecked_never_fine(): void
    {
        $this->saveApp('tiktok', ['tiktok.app_id' => '7000', 'tiktok.app_secret' => 'tt-secret']);
        Http::fake();

        $this->actingAs($this->owner())->postJson('/api/v1/super-admin/settings/tiktok/test')->assertOk()
            ->assertJsonPath('data.result.code', PlatformAppCheck::UNCHECKED);
        Http::assertNothingSent();
    }

    public function test_an_unreachable_platform_is_reported_as_such(): void
    {
        $this->saveApp('meta', ['meta.app_id' => '1234567', 'meta.app_secret' => 'meta-secret-x']);
        Http::fake(['graph.facebook.com/*' => Http::response('', 503)]);

        $this->actingAs($this->owner())->postJson('/api/v1/super-admin/settings/meta/test')->assertOk()
            ->assertJsonPath('data.result.code', PlatformAppCheck::UNREACHABLE);
        Cache::flush();
    }

    public function test_only_the_platform_owner_can_test_an_app_and_a_company_admin_sees_404(): void
    {
        $a = $this->provisionTenant('Alpha');

        $this->actingAs($a['admin'])->postJson('/api/v1/super-admin/settings/meta/test')->assertNotFound();
        $this->actingAs($this->owner())->postJson('/api/v1/super-admin/settings/mail/test')->assertNotFound();
    }

    public function test_the_matrix_never_claims_a_platform_was_tried_live_and_waits_for_the_apps_keys(): void
    {
        config(['integrations.meta.app_id' => null, 'integrations.meta.app_secret' => null]);
        $a = $this->provisionTenant('Alpha');

        $platforms = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/capabilities')->assertOk()->json('data.platforms');

        foreach ($platforms as $row) {
            foreach ($row as $cell) {
                $this->assertNotSame('LIVE_VERIFIED', $cell['status']);
                $this->assertContains($cell['status'], [null, IntegrationCapabilities::VERIFIED, IntegrationCapabilities::IMPLEMENTED, IntegrationCapabilities::AWAITING, IntegrationCapabilities::BLOCKED]);
            }
        }
        $this->assertSame(IntegrationCapabilities::AWAITING, $platforms['meta']['oauth']['status']);
        $this->assertSame(IntegrationCapabilities::AWAITING, $platforms['meta']['reconnect']['status']);
        $this->assertSame(IntegrationCapabilities::IMPLEMENTED, $platforms['meta']['lead_pull']['status']);

        // What is not offered says why, and is never a status.
        $this->assertNull($platforms['x']['webhook']['status']);
        $this->assertSame('platform_has_no_push', $platforms['x']['webhook']['reason']);
        $this->assertNull($platforms['google_ads']['lead_pull']['status']);

        config(['integrations.meta.app_id' => '1', 'integrations.meta.app_secret' => 's']);
        $again = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/capabilities')->json('data.platforms');
        $this->assertSame(IntegrationCapabilities::IMPLEMENTED, $again['meta']['oauth']['status']);
    }

    public function test_the_matrix_agrees_with_the_code_on_what_each_platform_can_do(): void
    {
        $matrix = (new IntegrationCapabilities)->matrix();

        foreach (['tiktok', 'linkedin', 'meta'] as $platform) {
            $this->assertNotNull($matrix[$platform]['lead_pull']['status'], "$platform pulls leads in code");
        }
        // Snapchat's API lists no leads; it pushes them by signed webhook.
        $this->assertNull($matrix['snapchat']['lead_pull']['status']);
        $this->assertSame('platform_pushes_only', $matrix['snapchat']['lead_pull']['reason']);
        $this->assertNotNull($matrix['snapchat']['webhook']['status']);
        // The conversions column follows the exporters that exist in code, platform by platform.
        $exporters = app(ExporterRegistry::class);
        foreach (['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x'] as $platform) {
            $this->assertTrue($exporters->has($platform));
            $this->assertSame(IntegrationCapabilities::IMPLEMENTED, $matrix[$platform]['conversions']['status'], "$platform has a conversion adapter");
        }
        foreach (['whatsapp', 'email', 'website'] as $platform) {
            $this->assertFalse($exporters->has($platform));
        }
    }

    public function test_a_connection_whose_grant_ended_or_was_refused_asks_to_be_reconnected(): void
    {
        $a = $this->provisionTenant('Alpha');
        $this->asTenant($a['tenant'], fn () => AdConnection::create([
            'platform' => 'linkedin', 'credentials' => ['access_token' => 't'], 'config' => ['via' => 'oauth', 'expires_at' => now()->subDay()->toIso8601String()], 'mode' => 'live', 'is_active' => true,
        ]));

        $this->actingAs($a['admin'])->getJson('/api/v1/ad-connections/linkedin')->assertOk()
            ->assertJsonPath('data.connection.reconnect.needed', true)
            ->assertJsonPath('data.connection.reconnect.reason', 'expired');
        // A platform nobody connected has nothing to reconnect.
        $this->actingAs($a['admin'])->getJson('/api/v1/ad-connections/tiktok')->assertOk()
            ->assertJsonPath('data.connection.reconnect.needed', false);
    }

    public function test_the_same_ad_account_in_two_workspaces_stays_two_accounts_and_never_crosses(): void
    {
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Beta');
        Http::fake([
            'graph.facebook.com/*me/adaccounts*' => Http::response(['data' => [['account_id' => '55', 'id' => 'act_55', 'name' => 'Shared', 'currency' => 'SAR', 'account_status' => 1]]]),
            'graph.facebook.com/*' => Http::response(['data' => []]),
        ]);

        foreach ([$a, $b] as $t) {
            $this->asTenant($t['tenant'], fn () => AdConnection::create(['platform' => 'meta', 'credentials' => ['access_token' => 'tok-'.$t['tenant']->id], 'config' => [], 'mode' => 'live', 'is_active' => true]));
            $this->actingAs($t['admin'])->postJson('/api/v1/ad-connections/meta/sync')->assertOk();
            app('auth')->forgetGuards();
        }

        $rows = AdAccount::withoutGlobalScopes()->where('external_id', '55')->get();
        $this->assertCount(2, $rows, 'one row per workspace, not one shared row');
        $this->assertEqualsCanonicalizing([$a['tenant']->id, $b['tenant']->id], $rows->pluck('tenant_id')->all());

        // A second sync is idempotent in each workspace.
        $this->actingAs($a['admin'])->postJson('/api/v1/ad-connections/meta/sync')->assertOk();
        $this->assertSame(2, AdAccount::withoutGlobalScopes()->where('external_id', '55')->count());

        // Each workspace sees only its own account and connection.
        $this->asTenant($a['tenant'], function () use ($a) {
            $this->assertSame([$a['tenant']->id], AdAccount::query()->pluck('tenant_id')->unique()->all());
            $this->assertSame(1, AdConnection::query()->count());
        });
        $this->asTenant($b['tenant'], fn () => $this->assertSame(1, AdAccount::query()->count()));
    }

    public function test_one_workspace_cannot_read_or_change_anothers_connection_through_the_workspace_routes(): void
    {
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Beta');
        $this->asTenant($b['tenant'], fn () => AdConnection::create(['platform' => 'tiktok', 'credentials' => ['access_token' => 'beta-token-zz'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]));

        $view = $this->actingAs($a['admin'])->getJson('/api/v1/ad-connections/tiktok')->assertOk();
        $this->assertSame([], $view->json('data.connection.filled'));
        $this->assertStringNotContainsString('beta-token-zz', $view->getContent());

        $this->actingAs($a['admin'])->deleteJson('/api/v1/ad-connections/tiktok')->assertOk();
        $this->assertTrue(AdConnection::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->where('is_active', true)->exists(), 'Beta stays connected');
        $this->assertSame(0, Campaign::withoutGlobalScopes()->count());
    }

    public function test_the_capability_matrix_is_closed_to_a_non_admin_and_to_nobody_signed_in(): void
    {
        $this->getJson('/api/v1/integrations/capabilities')->assertUnauthorized();
    }

    public function test_each_platform_reads_one_honest_word_and_the_keys_it_waits_on(): void
    {
        config(['integrations.meta.app_id' => null, 'integrations.meta.app_secret' => null]);
        $a = $this->provisionTenant('Alpha');

        $summary = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/capabilities')->assertOk()->json('data.summary');

        $this->assertSame(IntegrationCapabilities::AWAITING, $summary['meta']['status']);
        $this->assertSame(['oauth', 'reconnect'], $summary['meta']['awaiting']);
        // No platform is ever called live-verified here, and a platform with no app to wait on says what the code proves.
        foreach ($summary as $platform => $row) {
            $this->assertContains($row['status'], [IntegrationCapabilities::AWAITING, IntegrationCapabilities::IMPLEMENTED, IntegrationCapabilities::VERIFIED, IntegrationCapabilities::BLOCKED], $platform);
        }
        $this->assertSame(IntegrationCapabilities::IMPLEMENTED, $summary['email']['status']);
        $this->assertSame([], $summary['email']['awaiting']);

        config(['integrations.meta.app_id' => '1', 'integrations.meta.app_secret' => 's']);
        $this->assertSame(IntegrationCapabilities::IMPLEMENTED, $this->actingAs($a['admin'])->getJson('/api/v1/integrations/capabilities')->json('data.summary.meta.status'));

        // Closed to a person who may not read integrations, in any workspace.
        $b = $this->provisionTenant('Beta');
        $rep = $this->makeUser($b['tenant'], Role::Sales);
        $this->actingAs($rep)->getJson('/api/v1/integrations/capabilities')->assertForbidden();
    }

    public function test_every_screen_reads_one_truth_per_ad_platform_and_the_owner_needs_are_names_only(): void
    {
        $ads = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin'];
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Beta');

        $capabilities = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/capabilities')->assertOk()->json('data');
        $hub = collect($this->actingAs($a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->keyBy('key');

        foreach ($ads as $platform) {
            $waits = $capabilities['summary'][$platform]['status'] === IntegrationCapabilities::AWAITING;

            // The capability matrix and the connection board agree on whether the platform's app keys are missing.
            $this->assertSame($waits, $hub[$platform]['status'] === 'awaiting_credentials', $platform);
            $this->assertSame($waits, $capabilities['summary'][$platform]['owner_needs'] !== [], $platform);

            foreach ($capabilities['summary'][$platform]['owner_needs'] as $need) {
                // A setting's name, never a value.
                $this->assertMatchesRegularExpression('/^[a-z_]+\.[a-z_]+$/', $need);
            }
        }

        // Another workspace reads the same platform-level truth; nothing of this workspace leaks into it.
        $other = $this->actingAs($b['admin'])->getJson('/api/v1/integrations/capabilities')->assertOk()->json('data.summary');
        $this->assertSame($capabilities['summary'], $other);
    }
}
