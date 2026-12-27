<?php

namespace Tests\Feature;

use App\Domain\Insights\AnomalyDetector;
use App\Models\Anomaly;
use App\Models\Lead;
use App\Models\TenantSetting;
use App\Support\WorkspaceDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Today" for the anomaly rules is the workspace's day, not UTC's: between 21:00 and 24:00 UTC it is already tomorrow in Riyadh.
 */
class AnomalyWorkspaceDayTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(string $name, string $zone): array
    {
        $t = $this->provisionTenant($name);
        $this->asTenant($t['tenant'], fn () => TenantSetting::query()->firstOrFail()->forceFill(['timezone' => $zone])->save());

        $t['tenant']->unsetRelation('settings');

        return $t;
    }

    private function today(array $t): string
    {
        return $this->asTenant($t['tenant'], fn () => WorkspaceDay::today()->toDateString());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_day_turns_over_at_midnight_in_riyadh_and_at_midnight_in_utc(): void
    {
        $riyadh = $this->workspace('Day Riyadh', 'Asia/Riyadh');
        $utc = $this->workspace('Day UTC', 'UTC');

        // 23:59 in Riyadh is 20:59 UTC.
        Carbon::setTestNow('2026-12-27T23:59:00+03:00');
        $this->assertSame('2026-12-27', $this->today($riyadh));
        $this->assertSame('2026-12-27', $this->today($utc));

        // 00:01 in Riyadh is 21:01 UTC the day before: Riyadh has turned over, UTC has not.
        Carbon::setTestNow('2026-12-28T00:01:00+03:00');
        $this->assertSame('2026-12-28', $this->today($riyadh));
        $this->assertSame('2026-12-27', $this->today($utc));

        // 23:59 and 00:01 UTC.
        Carbon::setTestNow('2026-12-27T23:59:00+00:00');
        $this->assertSame('2026-12-28', $this->today($riyadh));
        $this->assertSame('2026-12-27', $this->today($utc));

        Carbon::setTestNow('2026-12-28T00:01:00+00:00');
        $this->assertSame('2026-12-28', $this->today($riyadh));
        $this->assertSame('2026-12-28', $this->today($utc));
    }

    public function test_the_detector_dates_its_findings_by_the_workspace_day_in_two_workspaces(): void
    {
        $riyadh = $this->workspace('Detect Riyadh', 'Asia/Riyadh');
        $utc = $this->workspace('Detect UTC', 'UTC');

        Carbon::setTestNow('2026-12-27T22:30:00+00:00'); // 01:30 on the 28th in Riyadh

        foreach ([$riyadh, $utc] as $t) {
            $this->asTenant($t['tenant'], function () {
                foreach (range(1, 4) as $i) {
                    $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);
                    DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays(5)]);
                }
            });
        }

        $detected = fn (array $t) => $this->asTenant($t['tenant'], fn () => collect(app(AnomalyDetector::class)->run())->first(fn (Anomaly $a) => $a->kind === 'assignment_delay'));

        $this->assertSame('2026-12-28', $detected($riyadh)->detected_on->toDateString());
        $this->assertSame('2026-12-27', $detected($utc)->detected_on->toDateString());
        $this->assertSame(1, $this->asTenant($utc['tenant'], fn () => Anomaly::query()->where('kind', 'assignment_delay')->count()), 'the other workspace\'s findings are not counted here');
    }
}
