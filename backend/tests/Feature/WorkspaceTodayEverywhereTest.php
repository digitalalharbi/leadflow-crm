<?php

namespace Tests\Feature;

use App\Models\TenantSetting;
use App\Support\WorkspaceDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Every "today" in the product is the workspace's day. UTC's midnight is 03:00 in Riyadh, so a rule that asks the server
 * clock for today answers a different day for three hours of every evening.
 */
class WorkspaceTodayEverywhereTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function workspace(string $name, string $zone): array
    {
        $t = $this->provisionTenant($name);
        $this->asTenant($t['tenant'], fn () => TenantSetting::query()->firstOrFail()->forceFill(['timezone' => $zone])->save());
        $t['tenant']->unsetRelation('settings');

        return $t;
    }

    /** @return array{0:string,1:string,2:string} today, start (UTC), end (UTC) */
    private function day(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => [WorkspaceDay::today()->toDateString(), WorkspaceDay::start()->toIso8601String(), WorkspaceDay::end()->toIso8601String()]);
    }

    public function test_the_day_edges_follow_each_workspaces_own_zone(): void
    {
        $riyadh = $this->workspace('Edge Riyadh', 'Asia/Riyadh');
        $utc = $this->workspace('Edge UTC', 'UTC');

        foreach ([
            // moment, riyadh today, utc today
            ['2026-12-27T23:59:00+03:00', '2026-12-27', '2026-12-27'],
            ['2026-12-28T00:01:00+03:00', '2026-12-28', '2026-12-27'],
            ['2026-12-27T23:59:00+00:00', '2026-12-28', '2026-12-27'],
            ['2026-12-28T00:01:00+00:00', '2026-12-28', '2026-12-28'],
        ] as [$moment, $inRiyadh, $inUtc]) {
            Carbon::setTestNow($moment);

            $this->assertSame($inRiyadh, $this->day($riyadh)[0], "Riyadh at {$moment}");
            $this->assertSame($inUtc, $this->day($utc)[0], "UTC at {$moment}");
        }

        // The Riyadh day starts at 21:00 UTC the evening before; the UTC workspace's starts at 00:00.
        Carbon::setTestNow('2026-12-27T22:30:00+00:00');
        $this->assertSame('2026-12-27T21:00:00+00:00', $this->day($riyadh)[1]);
        $this->assertSame('2026-12-27T00:00:00+00:00', $this->day($utc)[1]);
        $this->assertSame('2026-12-28T20:59:59+00:00', $this->day($riyadh)[2]);
    }

    public function test_no_rule_asks_the_server_clock_for_today(): void
    {
        $offenders = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'WorkspaceDay.php') {
                continue;
            }

            if (preg_match('/(?:Carbon|CarbonImmutable)::today\(\)|now\(\)->startOfDay\(\)/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = str_replace(app_path().'/', '', $file->getPathname());
            }
        }

        $this->assertSame([], $offenders, 'use WorkspaceDay::today() / start() / end()');
    }
}
