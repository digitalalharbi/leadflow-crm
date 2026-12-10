<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A source that keeps failing is asked less often, and one that recovers is asked normally again. */
class APullThatKeepsFailingBacksOffTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_wait_doubles_and_stops_at_six_hours(): void
    {
        $this->assertSame(5, Integration::backoffMinutes(1));
        $this->assertSame(10, Integration::backoffMinutes(2));
        $this->assertSame(20, Integration::backoffMinutes(3));
        $this->assertSame(360, Integration::backoffMinutes(50));
    }

    public function test_a_failed_pull_counts_the_failure_and_schedules_the_next_try(): void
    {
        $t = $this->provisionTenant('Backoff Co');
        Http::fake(['business-api.tiktok.com/*' => Http::response('boom', 500)]);

        $integration = $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'ok', 'advertiser_id' => '1'], 'config' => ['page_id' => '2'],
        ]));

        $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $integration));

        $this->asTenant($t['tenant'], function () use ($integration) {
            $fresh = $integration->fresh();
            $this->assertSame(1, $fresh->consecutive_failures);
            $this->assertTrue($fresh->isBackingOff());
        });
    }

    public function test_the_scheduled_poll_skips_a_source_that_is_backing_off(): void
    {
        $t = $this->provisionTenant('Skip Co');
        Http::fake();

        $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'ok', 'advertiser_id' => '1'], 'config' => ['page_id' => '2'],
            'consecutive_failures' => 3, 'next_attempt_at' => now()->addHour(),
        ]));

        $this->artisan('leadflow:pull-leads', ['--tenant' => $t['tenant']->slug])->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_source_whose_wait_is_over_is_asked_again(): void
    {
        $t = $this->provisionTenant('Retry Co');
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => []]], 200)]);

        $integration = $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'ok', 'advertiser_id' => '1'], 'config' => ['page_id' => '2'],
            'consecutive_failures' => 2, 'next_attempt_at' => now()->subMinute(),
        ]));

        $this->artisan('leadflow:pull-leads', ['--tenant' => $t['tenant']->slug]);

        $this->asTenant($t['tenant'], function () use ($integration) {
            $fresh = $integration->fresh();
            $this->assertSame(0, $fresh->consecutive_failures);
            $this->assertNull($fresh->next_attempt_at);
        });
    }
}
