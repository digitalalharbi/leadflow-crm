<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What a pull brought is kept for its own company; a quiet poll is not; a refused source says reconnect. */
class SyncHistoryTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('History Co');
    }

    private function meta(): Integration
    {
        return $this->asTenant($this->t['tenant'], fn () => tap(Integration::firstOrNew(['provider' => 'meta']), fn (Integration $i) => $i->fill([
            'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok'], 'config' => ['form_id' => '777'],
        ])->save()));
    }

    private function pull(Integration $integration): void
    {
        $this->asTenant($this->t['tenant'], fn () => app(LeadPuller::class)->pull($this->t['tenant'], $integration));
    }

    private function health(): array
    {
        return collect($this->actingAs($this->t['admin'])->getJson('/api/v1/integrations/health')->assertOk()->json('data.integrations'))->firstWhere('key', 'meta');
    }

    public function test_an_arrival_is_recorded_and_a_quiet_poll_is_not(): void
    {
        $row = ['id' => '1', 'field_data' => [['name' => 'full_name', 'values' => ['عميل']], ['name' => 'phone_number', 'values' => ['+966500000021']]]];
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [$row]])]);
        $integration = $this->meta();

        $this->pull($integration);
        $this->pull($integration->refresh());

        $this->actingAs($this->t['admin'])->getJson('/api/v1/integrations/sync-runs')->assertOk()
            ->assertJsonCount(1, 'data.runs')->assertJsonPath('data.runs.0.created', 1)->assertJsonPath('data.runs.0.provider', 'meta');
        $this->assertNotNull($this->health()['next_sync_at']);
        $this->assertFalse($this->health()['needs_reconnect']);

        $other = $this->provisionTenant('Other History');
        $this->actingAs($other['admin'])->getJson('/api/v1/integrations/sync-runs')->assertOk()->assertJsonCount(0, 'data.runs');
    }

    public function test_a_refused_credential_is_recorded_and_asks_for_reconnection(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response([], 401)]);

        $this->pull($this->meta());

        $this->assertSame(1, IntegrationSyncRun::withoutGlobalScopes()->whereNotNull('error')->count());
        $this->assertTrue($this->health()['needs_reconnect']);
    }
}
