<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Support\WorkspaceDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One window helper for every period: dates are the workspace's (Riyadh, UTC+3), instants are UTC. Frozen at the moments
 * where the two calendars disagree (21:00-24:00 UTC) and where they agree, the date of an instant, the series of dates,
 * the SQL grouping and a lead's place in the window must all say the same day.
 */
class WorkspaceDayWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, string}> frozen UTC instant => [workspace date today, window first day (7 days)] */
    public static function clocks(): array
    {
        return [
            '20:59 UTC, still the 27th' => ['2026-12-27T20:59:00+00:00', '2026-12-27', '2026-12-21'],
            '21:34 UTC, already the 28th' => ['2026-12-27T21:34:00+00:00', '2026-12-28', '2026-12-22'],
            '23:59 UTC, the 28th' => ['2026-12-27T23:59:00+00:00', '2026-12-28', '2026-12-22'],
            '00:01 UTC, the 28th' => ['2026-12-28T00:01:00+00:00', '2026-12-28', '2026-12-22'],
            '12:00 UTC, midday' => ['2026-12-28T12:00:00+00:00', '2026-12-28', '2026-12-22'],
        ];
    }

    /** @dataProvider clocks */
    public function test_the_window_dates_and_series_agree_at_every_clock(string $now, string $today, string $first): void
    {
        $t = $this->provisionTenant('Window Co');
        Carbon::setTestNow($now);

        $this->asTenant($t['tenant'], function () use ($today, $first) {
            [$from, $to] = WorkspaceDay::window(7);

            $this->assertSame($first, WorkspaceDay::date($from));
            $this->assertSame($today, WorkspaceDay::date($to));
            $this->assertSame($today, WorkspaceDay::today()->toDateString());
            $this->assertCount(7, WorkspaceDay::datesBetween($from, $to));
            $this->assertSame($first, WorkspaceDay::datesBetween($from, $to)[0]);
            $this->assertSame($today, WorkspaceDay::datesBetween($from, $to)[6]);
            $this->assertSame(WorkspaceDay::lastDays(7), WorkspaceDay::datesBetween($from, $to));
            $this->assertTrue($from->lte($to));
            $this->assertSame($first, WorkspaceDay::date(WorkspaceDay::startOf($first)));
            $this->assertSame($today, WorkspaceDay::date(WorkspaceDay::endOf($today)));
        });
    }

    /** @dataProvider clocks */
    public function test_a_lead_arriving_now_is_inside_the_default_window_and_its_day_is_today(string $now, string $today, string $first): void
    {
        $t = $this->provisionTenant('Arrival Co');
        Carbon::setTestNow($now);

        $this->asTenant($t['tenant'], function () use ($today, $first) {
            $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665088'.self::uniqueDigits(5), 'status' => 'new']);
            [$from, $to] = WorkspaceDay::window(7);

            $this->assertSame(1, Lead::query()->whereBetween('leads.created_at', [$from, $to])->count(), 'a lead that arrived now fell outside the default window');
            $this->assertSame(1, Lead::query()->where('leads.created_at', '>=', WorkspaceDay::startOf($today))->where('leads.created_at', '<=', WorkspaceDay::endOf($today))->count());
            $this->assertSame(0, Lead::query()->where('leads.created_at', '>=', WorkspaceDay::startOf($first))->where('leads.created_at', '<=', WorkspaceDay::endOf(Carbon::parse($today)->subDay()->toDateString()))->count());
            $this->assertSame($today, DB::table('leads')->where('id', $lead->id)->selectRaw(WorkspaceDay::sqlDay('created_at').' as d')->value('d'));
        });
    }
}
