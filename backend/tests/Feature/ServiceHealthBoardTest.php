<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The owner's per-platform health across workspaces: counts and classes only, never a message or a workspace name. */
class ServiceHealthBoardTest extends TestCase
{
    use RefreshDatabase;

    private function connect(array $tenant, string $platform, string $mode, ?string $error = null): void
    {
        app(TenantContext::class)->withTenant($tenant['tenant'], fn () => AdConnection::create([
            'platform' => $platform, 'mode' => $mode, 'credentials' => ['access_token' => 'tok-secret'], 'is_active' => true,
            'last_error' => $error, 'last_sync_ok_at' => $error ? null : now()->subHour(),
        ]));
    }

    public function test_a_company_user_gets_404_on_the_service_health_board(): void
    {
        $a = $this->provisionTenant('Alpha Realty');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/service-health')->assertNotFound();
    }

    public function test_the_owner_sees_live_and_sandbox_counts_and_classified_failures_without_names_or_messages(): void
    {
        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Alpha Realty');
        $b = $this->provisionTenant('Beta Realty');
        $this->connect($a, 'meta', 'live');
        $this->connect($b, 'meta', 'sandbox', 'Token expired for account act_999 Alpha Realty');

        $body = $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertOk();
        $meta = collect($body->json('data.platforms'))->firstWhere('platform', 'meta');

        $this->assertSame(2, $meta['connections']);
        $this->assertSame(1, $meta['live']);
        $this->assertSame(1, $meta['sandbox']);
        $this->assertSame(1, $meta['failing']);
        $this->assertSame(0.5, $meta['error_rate']);
        $this->assertSame(['sign_in' => 1], $meta['error_classes']);
        $this->assertNotNull($meta['last_sync_ok_at']);
        $raw = $body->getContent();
        $this->assertStringNotContainsString('act_999', $raw);
        $this->assertStringNotContainsString('Alpha Realty', $raw);
        $this->assertStringNotContainsString('tok-secret', $raw);
    }
}
