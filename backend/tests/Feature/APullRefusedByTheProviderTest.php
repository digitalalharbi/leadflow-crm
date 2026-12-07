<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A source that refuses our credential is shown as broken, not as connected. */
class APullRefusedByTheProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_401_from_the_provider_marks_the_connection_as_needing_attention(): void
    {
        $t = $this->provisionTenant('Pull Co');
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190]], 401)]);

        $integration = $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'dead'], 'config' => ['form_id' => '777'],
        ]));

        $result = $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $integration));

        $this->assertNotNull($result['error']);
        $this->asTenant($t['tenant'], function () use ($integration) {
            $this->assertSame(Integration::ERROR, $integration->fresh()->status);
            $this->assertNull($integration->fresh()->last_synced_at);
        });
    }

    public function test_a_tiktok_refusal_inside_a_200_is_not_read_as_no_new_leads(): void
    {
        $t = $this->provisionTenant('Tik Co');
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40105, 'message' => 'Access token is revoked'], 200)]);

        $integration = $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'revoked', 'advertiser_id' => '1'], 'config' => ['page_id' => '2'],
        ]));

        $result = $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $integration));

        $this->assertNotNull($result['error']);
        $this->assertSame(Integration::ERROR, $this->asTenant($t['tenant'], fn () => $integration->fresh()->status));
    }
}
