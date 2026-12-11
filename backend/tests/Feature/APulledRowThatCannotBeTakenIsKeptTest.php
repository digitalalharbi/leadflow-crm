<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\PullFailure;
use App\Services\Integrations\LeadPuller;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A row the pull could not ingest is listed with its reason, once, and without its contents. */
class APulledRowThatCannotBeTakenIsKeptTest extends TestCase
{
    use RefreshDatabase;

    private function tiktok(array $t): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'ok', 'advertiser_id' => '1'], 'config' => ['page_id' => '2'],
        ]));
    }

    private function failureFor(array $t, Integration $integration): PullFailure
    {
        return $this->asTenant($t['tenant'], function () use ($integration) {
            return PullFailure::create([
                'integration_id' => $integration->id, 'row_key' => 'lead-1', 'error' => 'RuntimeException',
                'first_failed_at' => now(), 'last_failed_at' => now(),
            ]);
        });
    }

    public function test_the_failures_of_a_source_are_listed_without_any_contents(): void
    {
        $t = $this->provisionTenant('Dead Letter Co');
        $integration = $this->tiktok($t);
        $this->failureFor($t, $integration);

        $this->actingAs($t['admin'])->getJson("/api/v1/integrations/{$integration->uuid}/failures")
            ->assertOk()
            ->assertJsonPath('data.failures.0.row_key', 'lead-1')
            ->assertJsonMissingPath('data.failures.0.payload');
    }

    public function test_another_workspace_cannot_read_them(): void
    {
        $a = $this->provisionTenant('Alpha Dead');
        $b = $this->provisionTenant('Beta Dead');
        $theirs = $this->tiktok($b);
        $this->failureFor($b, $theirs);

        $this->actingAs($a['admin'])->getJson("/api/v1/integrations/{$theirs->uuid}/failures")->assertNotFound();
    }

    public function test_a_row_that_throws_is_recorded_once_and_counted_again_on_the_next_pull(): void
    {
        $t = $this->provisionTenant('Retry Dead Co');
        $integration = $this->tiktok($t);
        Http::fake(['business-api.tiktok.com/*' => Http::response(['data' => ['list' => [['lead_id' => 'bad-1']]]])]);

        $this->mock(LeadIngestionService::class, fn ($m) => $m->shouldReceive('ingest')->andThrow(new \RuntimeException('boom')));

        foreach ([1, 2] as $_) {
            $result = $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $integration->fresh()));
            $this->assertSame(1, $result['failed']);
        }

        $this->asTenant($t['tenant'], function () {
            $this->assertSame(1, PullFailure::where('row_key', 'bad-1')->count());
            $this->assertSame(2, PullFailure::where('row_key', 'bad-1')->value('attempts'));
        });
    }
}
