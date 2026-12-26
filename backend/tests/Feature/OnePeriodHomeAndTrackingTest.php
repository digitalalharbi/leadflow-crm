<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Last 30 days" is 30 calendar days including today everywhere: the home screen sends today-29..today, and the
 * tracking origins must count the same leads for days=30, not a 31st day. Isolation: another workspace's lead is in neither.
 */
class OnePeriodHomeAndTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $tenant, string $platform, int $daysAgo): void
    {
        $this->asTenant($tenant['tenant'], function () use ($platform, $daysAgo) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665003'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform]);
            // Noon of that day, never later than now: the windows end now, and a lead cannot arrive in the future.
            $lead->forceFill(['created_at' => now()->subDays($daysAgo)->setTime(12, 0)->min(now())])->saveQuietly();
        });
    }

    public function test_the_same_thirty_days_give_the_same_platform_count_on_home_and_on_tracking(): void
    {
        $t = $this->provisionTenant('Window Co');
        $this->lead($t, 'snapchat', 0);
        $this->lead($t, 'snap', 29);   // the first day of the window
        $this->lead($t, 'snapchat', 30); // one day outside it
        $other = $this->provisionTenant('Window Else');
        $this->lead($other, 'snapchat', 1);

        $home = $this->actingAs($t['admin'])->getJson('/api/v1/dashboard?date_from='.now()->subDays(29)->toDateString().'&date_to='.now()->toDateString())
            ->assertOk()->json('data.charts.by_platform');
        $tracking = $this->actingAs($t['admin'])->getJson('/api/v1/tracking/origins?days=30')->assertOk()->json('data.platforms');

        $homeCount = collect($home)->firstWhere('key', 'snapchat')['count'];
        $trackingCount = collect($tracking)->firstWhere('platform', 'snapchat')['leads'];

        $this->assertSame(2, $homeCount);
        $this->assertSame($homeCount, $trackingCount);
    }
}
