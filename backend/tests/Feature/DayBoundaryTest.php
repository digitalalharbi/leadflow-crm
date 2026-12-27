<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\LeadIntelligence;
use App\Models\Lead;
use App\Models\LeadEngagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The workspace's day is Riyadh's (UTC+3), the server's clock is UTC: between 21:00 and 24:00 UTC the two dates differ.
 * Whatever counts "today" must agree with itself at both midnights, on a Friday and on a Sunday, with the clock frozen
 * on the PHP side and on the PostgreSQL side (SqlClock), so that no test or number depends on when it happens to run.
 */
class DayBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Boundary Co');
        $this->withoutJourney($this->t['tenant']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function boundaries(): array
    {
        return [
            'Friday 23:59 Riyadh' => ['2026-12-25T23:59:30+03:00'],
            'Saturday 00:01 Riyadh' => ['2026-12-26T00:01:00+03:00'],
            'Friday 23:59 UTC' => ['2026-12-25T23:59:30+00:00'],
            'Saturday 00:01 UTC' => ['2026-12-26T00:01:00+00:00'],
            'Sunday 23:59 Riyadh' => ['2026-12-27T23:59:30+03:00'],
            'Monday 00:01 Riyadh' => ['2026-12-28T00:01:00+03:00'],
            'Sunday 23:59 UTC' => ['2026-12-27T23:59:30+00:00'],
            'Monday 00:01 UTC' => ['2026-12-28T00:01:00+00:00'],
            'month end 23:59 Riyadh' => ['2026-12-31T23:59:30+03:00'],
            'new year 00:01 UTC' => ['2027-01-01T00:01:00+00:00'],
        ];
    }

    private function lead(array $attributes = []): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل حدود', 'phone_normalized' => '+9665009'.self::uniqueDigits(5),
            'status' => 'contacted', 'assigned_to' => $this->t['admin']->id, 'first_contact_at' => now()->subDays(2),
        ], $attributes)));
    }

    /**
     * @dataProvider boundaries
     */
    public function test_a_follow_up_is_in_exactly_one_of_overdue_and_later_today_at_every_boundary(string $instant): void
    {
        Carbon::setTestNow(Carbon::parse($instant));
        $tz = LeadCounters::timezoneFor($this->t['admin']);
        $endOfDay = now()->setTimezone($tz)->endOfDay();

        $past = $this->lead(['next_follow_up_at' => now()->subSeconds(20)]);
        $ahead = $this->lead(['next_follow_up_at' => now()->addSeconds(10)->min($endOfDay->copy()->subSecond())]);
        $tomorrow = $this->lead(['next_follow_up_at' => $endOfDay->copy()->addSecond()]);

        $ids = fn (string $rule) => $this->asTenant($this->t['tenant'], fn () => LeadCounters::apply(Lead::query(), $rule, $tz)->pluck('uuid')->all());

        $this->assertSame([$past->uuid], $ids('overdue'));
        $this->assertSame([$ahead->uuid], $ids('due_later_today'));
        $this->assertEqualsCanonicalizing([$past->uuid, $ahead->uuid], $ids('due_today'), 'due today is what is past plus what is ahead, never tomorrow');
        $this->assertNotContains($tomorrow->uuid, $ids('due_today'));
    }

    /**
     * @dataProvider boundaries
     */
    public function test_the_fourteen_day_trend_buckets_by_the_workspace_day_at_every_boundary(string $instant): void
    {
        Carbon::setTestNow(Carbon::parse($instant));
        $tz = LeadCounters::timezoneFor($this->t['admin']);
        $lead = $this->lead();

        $startOfToday = now()->setTimezone($tz)->startOfDay();
        $this->asTenant($this->t['tenant'], function () use ($lead, $startOfToday) {
            // The first and the last second of the workspace's day, and the last second of the day before.
            foreach ([$startOfToday->copy(), now()->copy(), $startOfToday->copy()->subSecond()] as $at) {
                LeadEngagement::create(['lead_id' => $lead->id, 'type' => LeadEngagement::FILE_OPENED, 'happened_at' => $at->copy()->utc()]);
            }
        });

        $trend = $this->asTenant($this->t['tenant'], fn () => app(LeadIntelligence::class)->for($lead->fresh()))['trend'];

        $this->assertCount(14, $trend);
        $this->assertSame(2, $trend[13], 'today, in the workspace day, holds the two events of today');
        $this->assertSame(1, $trend[12], 'the last second of yesterday is yesterday, not today');
    }
}
