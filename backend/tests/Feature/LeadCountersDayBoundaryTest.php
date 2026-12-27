<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Today" is the workspace's day, and every rule reads one application clock. Time is frozen at 23:59 and 00:01 workspace time
 * (a workspace in Riyadh and one in UTC), so the answer cannot depend on when CI happens to run. Before the rules shared one
 * instant, a lead due seconds before midnight fell between the database's "now" and the application's end of day.
 */
class LeadCountersDayBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ids(array $t, string $rule): array
    {
        return $this->asTenant($t['tenant'], fn () => LeadCounters::apply(Lead::query(), $rule, LeadCounters::timezoneFor($t['admin']))->pluck('uuid')->all());
    }

    private function lead(array $t, Carbon $due): string
    {
        return $this->asTenant($t['tenant'], function () use ($t, $due) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'contacted', 'assigned_to' => $t['admin']->id]);
            Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['next_follow_up_at' => $due->copy()->utc(), 'first_contact_at' => '2026-11-01 08:00:00', 'last_contact_at' => $due->copy()->utc()->subHour()]);

            return $lead->uuid;
        });
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function moments(): array
    {
        return [
            'riyadh 23:59:30' => ['Asia/Riyadh', '2026-12-26 23:59:30'],
            'riyadh 00:01' => ['Asia/Riyadh', '2026-12-27 00:01:00'],
            'utc 23:59:55' => ['UTC', '2026-12-26 23:59:55'],
            'utc 00:01' => ['UTC', '2026-12-27 00:01:00'],
        ];
    }

    #[DataProvider('moments')]
    public function test_a_lead_due_later_today_is_overdue_never_and_a_past_one_never_later_today(string $zone, string $local): void
    {
        $t = $this->provisionTenant('Boundary '.$zone);
        $this->asTenant($t['tenant'], fn () => $t['tenant']->settings->forceFill(['timezone' => $zone])->save());
        $t['admin']->refresh();

        $now = Carbon::parse($local, $zone);
        Carbon::setTestNow($now->copy()->utc());

        $end = $now->copy()->endOfDay();
        $past = $this->lead($t, $now->copy()->subHours(3));
        $ahead = $this->lead($t, $now->copy()->addSeconds(max(1, (int) ($now->diffInSeconds($end) / 2))));
        $tomorrow = $this->lead($t, $now->copy()->addDay()->addMinute());

        $this->assertSame([$past], $this->ids($t, 'overdue'));
        $this->assertSame([$ahead], $this->ids($t, 'due_later_today'));
        $this->assertEqualsCanonicalizing([$past, $ahead], $this->ids($t, 'due_today'));
        $this->assertNotContains($tomorrow, $this->ids($t, 'due_today'));
        // A lead is overdue or due later today, never both: the two lists add up to "due today".
        $this->assertCount(count($this->ids($t, 'due_today')), array_merge($this->ids($t, 'overdue'), $this->ids($t, 'due_later_today')));
    }

    public function test_another_workspace_day_does_not_move_this_one(): void
    {
        $riyadh = $this->provisionTenant('Boundary R');
        $utc = $this->provisionTenant('Boundary U');
        $this->asTenant($riyadh['tenant'], fn () => $riyadh['tenant']->settings->forceFill(['timezone' => 'Asia/Riyadh'])->save());
        $riyadh['admin']->refresh();
        $this->asTenant($utc['tenant'], fn () => $utc['tenant']->settings->forceFill(['timezone' => 'UTC'])->save());
        $utc['admin']->refresh();

        // 21:30 UTC is 00:30 the next day in Riyadh and still 21:30 the same day in UTC; 00:30 UTC is 03:30 in Riyadh.
        Carbon::setTestNow(Carbon::parse('2026-12-26 21:30:00', 'UTC'));
        $due = Carbon::parse('2026-12-27 00:30:00', 'UTC');
        $r = $this->lead($riyadh, $due);
        $u = $this->lead($utc, $due);

        $this->assertSame([$r], $this->ids($riyadh, 'due_later_today'), 'still today in Riyadh');
        $this->assertSame([], $this->ids($utc, 'due_today'), 'tomorrow in UTC');
        $this->assertSame([], $this->ids($riyadh, 'overdue') + $this->ids($utc, 'overdue'));
        $this->assertNotSame($r, $u);
    }
}
