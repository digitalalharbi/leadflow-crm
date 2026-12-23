<?php

namespace Tests\Feature;

use App\Domain\Platform\PlatformSettings;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The platform's own settings, from the console instead of the server's .env: who may touch them, that a secret never
 * comes back, that a saved value really reaches the code that reads it, and that clearing one hands it back.
 */
class PlatformSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makePlatformOwner();
    }

    public function test_a_company_user_gets_404_and_cannot_change_anything(): void
    {
        $a = $this->provisionTenant('Alpha Realty');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/settings')->assertNotFound();
        $this->actingAs($a['admin'])->patchJson('/api/v1/super-admin/settings', ['values' => ['meta.app_id' => '123']])->assertNotFound();
        $this->assertDatabaseCount('platform_settings', 0);
    }

    public function test_a_saved_value_reaches_config_and_a_secret_is_never_returned(): void
    {
        $response = $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => [
            'meta.app_id' => '1234567890',
            'meta.app_secret' => 'TOP-SECRET-VALUE-9f2c',
            'bounce.enabled' => true,
        ]])->assertOk();

        $this->assertStringNotContainsString('TOP-SECRET-VALUE-9f2c', $response->getContent());

        $byKey = collect($response->json('data.settings'))->keyBy('key');
        $this->assertSame('console', $byKey['meta.app_id']['source']);
        // An app id is write-only too: the console learns that it is set and its last four characters, never the id.
        $this->assertNull($byKey['meta.app_id']['value']);
        $this->assertSame('••••7890', $byKey['meta.app_id']['mask']);
        $this->assertStringNotContainsString('1234567890', $response->getContent());
        $this->assertSame('console', $byKey['meta.app_secret']['source']);
        $this->assertTrue($byKey['meta.app_secret']['configured']);
        $this->assertNull($byKey['meta.app_secret']['value']);

        // The code that reads config sees them — after the next boot, as it will in the next request or job.
        app(PlatformSettings::class)->apply();
        $this->assertSame('1234567890', config('integrations.meta.app_id'));
        $this->assertSame('TOP-SECRET-VALUE-9f2c', config('integrations.meta.app_secret'));
        $this->assertTrue(config('services.bounce_mailbox.enabled'));

        // Read again, it still carries no secret.
        $this->actingAs($this->owner)->getJson('/api/v1/super-admin/settings')->assertOk();
        $this->assertStringNotContainsString('TOP-SECRET-VALUE-9f2c', $this->actingAs($this->owner)->getJson('/api/v1/super-admin/settings')->getContent());
    }

    public function test_the_value_is_encrypted_at_rest(): void
    {
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['tiktok.app_secret' => 'plain-tiktok-secret']])->assertOk();

        $raw = DB::table('platform_settings')->where('key', 'tiktok.app_secret')->value('value');
        $this->assertNotSame('plain-tiktok-secret', $raw);
        $this->assertStringNotContainsString('plain-tiktok-secret', (string) $raw);
        $this->assertSame('plain-tiktok-secret', PlatformSetting::where('key', 'tiktok.app_secret')->first()->value);
    }

    public function test_an_empty_secret_leaves_it_alone_and_null_hands_it_back_to_the_server(): void
    {
        // The server's environment, as the next boot would find it.
        config(['integrations.snapchat.client_id' => 'from-the-server-env']);
        $this->app->forgetInstance(PlatformSettings::class);
        app(PlatformSettings::class)->apply();

        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['snapchat.client_id' => 'from-the-console', 'snapchat.client_secret' => 'first']])->assertOk();
        app(PlatformSettings::class)->apply();
        $this->assertSame('from-the-console', config('integrations.snapchat.client_id'));

        // A form saved without retyping the password.
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['snapchat.client_id' => 'again']])->assertOk();
        $this->assertSame('first', PlatformSetting::where('key', 'snapchat.client_secret')->first()->value);

        // Clearing returns the setting to what the server's environment gave it.
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['snapchat.client_id' => null, 'snapchat.client_secret' => null]])->assertOk();
        app(PlatformSettings::class)->apply();
        $this->assertSame('from-the-server-env', config('integrations.snapchat.client_id'));
        $this->assertDatabaseCount('platform_settings', 0);
    }

    public function test_config_nobody_saved_is_left_alone_when_settings_are_applied_again(): void
    {
        // A queued job re-applies the settings; a value set at runtime for a key with no saved row must survive it.
        config(['mail.mailers.smtp.host' => 'set-at-runtime']);
        app(PlatformSettings::class)->apply();

        $this->assertSame('set-at-runtime', config('mail.mailers.smtp.host'));
    }

    public function test_an_unknown_key_and_a_bad_value_are_refused_and_nothing_is_saved(): void
    {
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['app.key' => 'x']])->assertUnprocessable();
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['database.default' => 'x']])->assertUnprocessable();

        // One bad value in a batch saves none of it.
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => [
            'meta.app_id' => '999',
            'mail.from_address' => 'not-an-email',
            'bounce.port' => 70000,
            'marketing.workspace' => 'Has Spaces',
        ]])->assertUnprocessable()->assertJsonValidationErrors(['values.mail.from_address', 'values.bounce.port', 'values.marketing.workspace']);

        $this->assertDatabaseCount('platform_settings', 0);
    }

    public function test_the_trail_names_the_keys_and_never_the_values(): void
    {
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => [
            'meta.app_id' => '1234567890',
            'meta.app_secret' => 'TOP-SECRET-VALUE-9f2c',
        ]])->assertOk();
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['meta.app_id' => null]])->assertOk();

        $logs = PlatformAuditLog::where('action', 'platform.settings.updated')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing(['meta.app_id', 'meta.app_secret'], $logs[0]->changes['set']);
        $this->assertSame(['meta.app_id'], $logs[1]->changes['cleared']);

        $dump = json_encode($logs->map->changes);
        $this->assertStringNotContainsString('TOP-SECRET-VALUE-9f2c', $dump);
        $this->assertStringNotContainsString('1234567890', $dump);
    }

    public function test_the_marketing_workspace_set_in_the_console_is_the_one_the_site_reads(): void
    {
        $this->actingAs($this->owner)->patchJson('/api/v1/super-admin/settings', ['values' => ['marketing.workspace' => 'mohtam-test']])->assertOk();

        app(PlatformSettings::class)->apply();
        $this->assertSame('mohtam-test', config('platform.marketing_workspace'));
    }
}
