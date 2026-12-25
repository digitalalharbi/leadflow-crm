<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The home screen's response speed and the manager's contact-coverage speed read one clock: the first attempt by a
 * person. A first_contact_at an automation stamped is not a reply, so it can no longer make the median read seconds.
 * Isolation: another workspace's attempted lead is in neither number.
 */
class OneFirstResponseClockTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $tenant, int $waitedMinutes, bool $attempted, bool $automated = false): void
    {
        $this->asTenant($tenant['tenant'], function () use ($waitedMinutes, $attempted, $automated) {
            $lead = Lead::create([
                'full_name' => 'عميل',
                'phone_normalized' => '+9665002'.self::uniqueDigits(5),
                'status' => 'new',
            ]);
            $created = now()->subDay();
            $lead->forceFill([
                'created_at' => $created,
                'first_contact_at' => $attempted || $automated ? $created->copy()->addMinutes($automated ? 0 : $waitedMinutes) : null,
                'first_attempt_at' => $attempted ? $created->copy()->addMinutes($waitedMinutes) : null,
            ])->saveQuietly();
        });
    }

    public function test_home_median_and_the_contact_coverage_median_are_the_same_number_on_the_same_data(): void
    {
        $t = $this->provisionTenant('Clock Co');
        foreach ([10, 20, 600] as $m) {
            $this->lead($t, $m, true);
        }
        // Stamped by an automation, never tried by a person: not in the speed, and counted as awaiting.
        $this->lead($t, 0, false, true);
        $this->lead($t, 0, false);

        $other = $this->provisionTenant('Else Co');
        $this->lead($other, 1, true);

        $home = $this->actingAs($t['admin'])->getJson('/api/v1/dashboard')->assertOk()->json('data.response_time');
        $cov = $this->actingAs($t['admin'])->getJson('/api/v1/reports/contact-coverage?days=7')->assertOk()->json('data.metrics');

        $this->assertSame(3, $home['contacted']);
        $this->assertSame(2, $home['uncontacted']);
        $this->assertSame(20.0 * 60, (float) $home['median_seconds']);
        $this->assertEquals($home['median_seconds'] / 60, $cov['first_attempt_minutes']['median']);
        $this->assertSame($home['uncontacted'], $cov['without_attempt']['count']);

        $pipeline = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/overview')->assertOk()->json('data.health');
        $this->assertEquals($home['median_seconds'], $pipeline['median_response_seconds']);
    }
}
