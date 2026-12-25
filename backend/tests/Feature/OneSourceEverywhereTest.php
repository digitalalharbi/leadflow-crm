<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One platform family is one source on every surface: the home screen, the tracking screen and the campaigns/report
 * attribution count snap and snapchat, facebook and meta, as one row, and the number is the same everywhere.
 * Isolation: another workspace's leads are in none of them.
 */
class OneSourceEverywhereTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $tenant, string $platform): void
    {
        $this->asTenant($tenant['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665005'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $platform]));
    }

    public function test_home_tracking_and_the_source_attribution_count_each_family_once_and_the_same(): void
    {
        $t = $this->provisionTenant('One Source Co');
        foreach (['snap', 'snapchat', 'snap', 'facebook', 'meta', 'instagram', 'tiktok'] as $p) {
            $this->lead($t, $p);
        }
        $other = $this->provisionTenant('Else Source Co');
        $this->lead($other, 'snapchat');

        $as = fn (string $url) => $this->actingAs($t['admin'])->getJson($url)->assertOk()->json('data');

        $home = collect($as('/api/v1/dashboard')['charts']['by_platform'])->pluck('count', 'key');
        $tracking = collect($as('/api/v1/tracking/origins?days=30')['platforms'])->pluck('leads', 'platform');
        $attribution = collect($as('/api/v1/reports/marketing-sales')['source_attribution']['rows']);

        $this->assertSame(3, $attribution->first(fn ($r) => in_array('snap', $r['values'], true))['leads']);
        $this->assertSame(3, $attribution->first(fn ($r) => in_array('facebook', $r['values'], true))['leads']);
        $this->assertSame(['snap', 'snapchat'], collect($attribution->first(fn ($r) => in_array('snap', $r['values'], true))['values'])->sort()->values()->all());

        // The same family, the same number, on all three surfaces.
        $this->assertSame(3, $tracking['snapchat']);
        $this->assertSame(3, $tracking['meta']);
        $this->assertSame(3, $home->only(['snap', 'snapchat'])->sum());
        $this->assertSame(3, $home->only(['facebook', 'meta', 'instagram'])->sum());
        // One row per family: seven leads in three families.
        $this->assertCount(3, $attribution);
        $this->assertSame(7, $attribution->sum('leads'));
    }
}
