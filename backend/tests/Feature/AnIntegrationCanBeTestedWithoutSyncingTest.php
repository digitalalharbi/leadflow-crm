<?php

namespace Tests\Feature;

use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** "Test connection" asks the source and changes nothing. */
class AnIntegrationCanBeTestedWithoutSyncingTest extends TestCase
{
    use RefreshDatabase;

    private function tiktok(array $t): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'ok', 'advertiser_id' => '1'], 'config' => ['page_id' => '2'],
        ]));
    }

    public function test_a_working_source_reports_ok_and_nothing_is_ingested_or_stamped(): void
    {
        $t = $this->provisionTenant('Probe Co');
        Http::fake(['business-api.tiktok.com/*' => Http::response(['data' => ['list' => [['lead_id' => 'a']]]])]);
        $integration = $this->tiktok($t);

        $this->actingAs($t['admin'])->postJson("/api/v1/integrations/{$integration->uuid}/test")
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.fetched', 1);

        $this->asTenant($t['tenant'], function () use ($integration) {
            $this->assertNull($integration->fresh()->last_synced_at);
            $this->assertSame(0, $integration->fresh()->consecutive_failures);
        });
    }

    public function test_a_failing_source_reports_the_error_without_starting_a_back_off(): void
    {
        $t = $this->provisionTenant('Probe Fail Co');
        Http::fake(['business-api.tiktok.com/*' => Http::response('boom', 500)]);
        $integration = $this->tiktok($t);

        $this->actingAs($t['admin'])->postJson("/api/v1/integrations/{$integration->uuid}/test")
            ->assertOk()
            ->assertJsonPath('data.ok', false);

        $this->asTenant($t['tenant'], function () use ($integration) {
            $this->assertSame(0, $integration->fresh()->consecutive_failures);
            $this->assertNull($integration->fresh()->next_attempt_at);
        });
    }

    public function test_another_workspaces_integration_is_not_found(): void
    {
        $a = $this->provisionTenant('Alpha Probe');
        $b = $this->provisionTenant('Beta Probe');
        $theirs = $this->tiktok($b);

        $this->actingAs($a['admin'])->postJson("/api/v1/integrations/{$theirs->uuid}/test")->assertNotFound();
    }
}
