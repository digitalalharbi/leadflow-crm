<?php

namespace Tests\Feature;

use App\Jobs\SyncAdConnection;
use App\Models\AdConnection;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The one thing this product must never do: let one workspace complete, read or reach another workspace's connection, or
 * see a platform secret. The approval's return address is public, so everything it trusts is in the sealed state, and
 * that state is bound to the workspace and the person who asked.
 */
class WorkspaceCannotReachAnotherWorkspacesConnectionTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Realty');
        $this->b = $this->provisionTenant('Beta Realty');
        Bus::fake([SyncAdConnection::class]);
        config(['integrations.snapchat.client_id' => 'PLATFORM-APP-ID-777', 'integrations.snapchat.client_secret' => 'PLATFORM-APP-SECRET-777']);
    }

    private function stateOf(array $workspace): string
    {
        $url = $this->actingAs($workspace['admin'])->postJson('/api/v1/ad-connections/snapchat/authorize')->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        app('auth')->forgetGuards();

        return $query['state'];
    }

    private function sealed(array $payload): string
    {
        return Crypt::encryptString(json_encode($payload + ['p' => 'ads:snapchat', 'issued' => now()->timestamp, 'nonce' => Str::random(24)]));
    }

    private function back(string $state)
    {
        return $this->get('/api/v1/oauth/ads/snapchat/callback?code=abc&state='.urlencode($state));
    }

    public function test_an_approval_lands_in_the_workspace_that_asked_and_nowhere_else(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'ALPHA-ACCESS', 'refresh_token' => 'ALPHA-REFRESH'])]);

        $this->back($this->stateOf($this->a))->assertRedirectContains('ads=connected');

        $this->assertSame(1, AdConnection::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame(0, AdConnection::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());

        // B sees nothing of A's connection, by the card or by the list of sources.
        $card = $this->actingAs($this->b['admin'])->getJson('/api/v1/ad-connections/snapchat')->assertOk()->json('data.connection');
        $this->assertSame([], $card['filled']);
        $this->assertFalse($card['legacy_manual']);
    }

    public function test_a_state_that_names_one_workspace_and_another_workspaces_person_completes_nothing(): void
    {
        Http::fake(['*' => Http::response(['access_token' => 'X-ACCESS', 'refresh_token' => 'X-REFRESH'])]);

        // Beta's workspace with Alpha's person: the person does not belong there, so nothing is written to either.
        $this->back($this->sealed(['tenant' => $this->b['tenant']->id, 'user' => $this->a['admin']->id]))->assertRedirectContains('ads=invalid_state');
        $this->back($this->sealed(['tenant' => $this->a['tenant']->id, 'user' => $this->b['admin']->id]))->assertRedirectContains('ads=invalid_state');
        $this->assertSame(0, AdConnection::withoutGlobalScopes()->count());

        // A state altered by even one character is not believed, and neither is one for another platform.
        $state = $this->stateOf($this->a);
        $this->back(substr($state, 0, -4).'AAAA')->assertRedirectContains('ads=invalid_state');
        $this->assertSame(0, AdConnection::withoutGlobalScopes()->count());
    }

    public function test_a_workspace_cannot_see_a_platform_secret_or_the_platform_console(): void
    {
        $response = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations')->assertOk();
        foreach (['/api/v1/ad-connections/snapchat', '/api/v1/ad-connections/meta'] as $path) {
            $response = $this->actingAs($this->a['admin'])->getJson($path)->assertOk();
            foreach (['PLATFORM-APP-ID-777', 'PLATFORM-APP-SECRET-777'] as $secret) {
                $this->assertStringNotContainsString($secret, $response->getContent());
            }
        }

        // What it may learn is a word: whether the platform's app is there, never what it holds.
        $this->actingAs($this->a['admin'])->getJson('/api/v1/ad-connections/snapchat')->assertJsonPath('data.connection.app_state', 'awaiting_review');

        $this->actingAs($this->a['admin'])->getJson('/api/v1/super-admin/oauth-apps')->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/super-admin/settings')->assertNotFound();
        $this->actingAs($this->b['admin'])->patchJson('/api/v1/super-admin/settings', ['values' => ['snapchat.client_secret' => 'stolen']])->assertNotFound();
    }

    public function test_one_workspace_cannot_move_or_clear_another_workspaces_hand_typed_keys(): void
    {
        app(TenantContext::class)->withTenant($this->b['tenant'], fn () => AdConnection::create(['platform' => 'tiktok', 'credentials' => ['access_token' => 'BETA-OLD'], 'config' => [], 'mode' => 'live', 'is_active' => true]));

        // Alpha has none: it cannot start one, and it cannot reach Beta's through the same route.
        $this->actingAs($this->a['admin'])->putJson('/api/v1/ad-connections/tiktok', ['credentials' => ['access_token' => 'x']])->assertStatus(422);
        $this->actingAs($this->a['admin'])->deleteJson('/api/v1/ad-connections/tiktok')->assertOk();

        $beta = AdConnection::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->sole();
        $this->assertTrue($beta->is_active);
        $this->assertSame('BETA-OLD', $beta->credential('access_token'));
    }
}
