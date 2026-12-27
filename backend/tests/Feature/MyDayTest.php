<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Domain\Work\MyDay;
use App\Enums\Role;
use App\Events\LeadOutcomeRecorded;
use App\Models\Appointment;
use App\Models\FollowUp;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A rep's day as one queue, and the team's queue health.
 *
 * What these protect: the day holds only the person's own leads; each chip's count is the list behind it
 * (and the Leads list's named view returns the same rows); a lead on three lists is one row; and nobody
 * reads another workspace's day, or a colleague's.
 */
class MyDayTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Day Co');
        $this->withoutJourney($this->t['tenant']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(array $attributes = [], ?Carbon $createdAt = null): Lead
    {
        return $this->asTenant($this->t['tenant'], function () use ($attributes, $createdAt) {
            $lead = Lead::create([
                'full_name' => 'عميل '.random_int(100, 999),
                'phone_normalized' => '+9665003'.self::uniqueDigits(5),
                'status' => 'new',
                'assigned_to' => $attributes['assigned_to'] ?? $this->t['admin']->id,
            ]);

            // Clock columns are not mass-assignable: set them the way the system does, without events.
            $clock = array_diff_key($attributes, ['assigned_to' => 1]) + ($createdAt ? ['created_at' => $createdAt] : []);

            if ($clock !== []) {
                Lead::withoutGlobalScopes()->whereKey($lead->id)->update($clock);
            }

            return $lead->fresh();
        });
    }

    private function followUp(Lead $lead, Carbon $due): FollowUp
    {
        return $this->asTenant($this->t['tenant'], fn () => FollowUp::create([
            'lead_id' => $lead->id, 'assigned_to' => $lead->assigned_to, 'created_by' => $this->t['admin']->id,
            'due_at' => $due, 'status' => FollowUp::PENDING,
        ]));
    }

    /**
     * A moment that is still ahead and still today in the workspace's day. Five minutes from now, except in the last five
     * minutes of the day (CI ran at 23:55 Riyadh time), where five minutes from now is tomorrow: then half of what is left.
     */
    private function laterToday(): Carbon
    {
        $end = now()->setTimezone(LeadCounters::timezoneFor($this->t['admin']))->endOfDay();
        $soon = now()->addMinutes(5);

        return $soon->lt($end) ? $soon : now()->addSeconds((int) (now()->diffInSeconds($end) / 2));
    }

    /**
     * A moment that is already past and still today in the workspace's day. Three hours ago, except in the first three hours
     * of the day (Riyadh midnight is 21:00 UTC), where three hours ago is yesterday: then half of what has passed of the day.
     */
    private function earlierToday(): Carbon
    {
        $start = now()->setTimezone(LeadCounters::timezoneFor($this->t['admin']))->startOfDay();
        $ago = now()->subHours(3);

        return $ago->gt($start) ? $ago : now()->subSeconds((int) (max(2, $start->diffInSeconds(now())) / 2));
    }

    private function day(): array
    {
        return $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day')->assertOk()->json('data');
    }

    public function test_the_day_merges_five_kinds_into_one_ordered_queue_one_row_per_lead(): void
    {
        $fresh = $this->lead(createdAt: now()->subMinutes(5));
        $reply = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDay(), 'last_contact_at' => now()->subHours(3), 'last_customer_message_at' => now()->subHour()]);
        $visit = $this->lead(['status' => 'appointment', 'first_contact_at' => now()->subDay()]);
        $this->asTenant($this->t['tenant'], fn () => Appointment::create(['lead_id' => $visit->id, 'assigned_to' => $this->t['admin']->id, 'scheduled_at' => now()->setTimezone(LeadCounters::timezoneFor($this->t['admin']))->startOfDay()->addMinute(), 'status' => 'confirmed']));
        $late = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(3)]);
        $this->followUp($late, now()->subHours(5));
        $today = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(3)]);
        $this->followUp($today, $this->laterToday());
        // On two lists at once: still one row, under the more urgent kind.
        $both = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(2), 'last_contact_at' => now()->subDay(), 'last_customer_message_at' => now()->subMinutes(30)]);
        $this->followUp($both, now()->subHour());

        $data = $this->day();
        $kinds = collect($data['items'])->mapWithKeys(fn ($i) => [$i['id'] => $i['kind']]);

        $this->assertCount(6, $data['items']);
        $this->assertSame('first_contact', $kinds[$fresh->uuid]);
        $this->assertSame('reply', $kinds[$reply->uuid]);
        $this->assertSame('reply', $kinds[$both->uuid]);
        $this->assertSame('appointment', $kinds[$visit->uuid]);
        $this->assertSame('overdue', $kinds[$late->uuid]);
        $this->assertSame('today', $kinds[$today->uuid]);
        $this->assertContains('overdue', collect($data['items'])->firstWhere('id', $both->uuid)['kinds']);

        // Most urgent kind first, and in the order the kinds are listed.
        $order = collect($data['items'])->pluck('kind')->map(fn ($k) => array_search($k, MyDay::PRIMARY))->all();
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);

        $this->assertSame(6, $data['counts']['total']);
        $this->assertEquals(['first_contact' => 1, 'reply' => 2, 'appointment' => 1, 'overdue' => 2, 'today' => 1], collect($data['counts'])->except(['total', 'sla_breached', 'ready', 'unassigned'])->all());
    }

    public function test_a_first_contact_lead_carries_a_visible_countdown(): void
    {
        $this->lead(createdAt: now()->subMinutes(25));
        $item = $this->day()['items'][0];

        $this->assertSame('first_contact', $item['sla']['kind']);
        $this->assertSame('due_soon', $item['sla']['state']);
        $this->assertContains($item['sla']['minutes_left'], [4, 5]);

        Carbon::setTestNow(now()->addMinutes(10));
    }

    public function test_each_count_equals_the_list_the_leads_screen_opens(): void
    {
        $this->lead(createdAt: now()->subHours(2));
        $this->lead(createdAt: now()->subHours(1));
        $late = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(3)]);
        $this->followUp($late, now()->subHours(5));
        $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDay(), 'last_customer_message_at' => now()->subHour()]);
        $this->followUp($this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDay()]), $this->laterToday());

        $counts = $this->day()['counts'];

        foreach (['overdue' => 'overdue', 'reply' => 'reply_waiting', 'today' => 'due_later_today'] as $kind => $view) {
            $rows = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads?view={$view}&assigned_to[]={$this->t['admin']->uuid}&per_page=100")->assertOk()->json('data');
            $this->assertCount($counts[$kind], $rows, "{$kind} chip and its list must agree");
        }

        $this->assertSame(1, $counts['overdue']);
        $this->assertSame(1, $counts['reply']);
        $this->assertSame(1, $counts['today']);
        $this->assertSame(2, $counts['first_contact']);
    }

    public function test_due_later_today_never_shares_a_lead_with_overdue_while_due_today_still_includes_it(): void
    {
        $past = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(2), 'next_follow_up_at' => $this->earlierToday()]);
        $later = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(2), 'next_follow_up_at' => $this->laterToday()]);
        $tomorrow = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(2), 'next_follow_up_at' => now()->addDay()]);

        $ids = fn (string $rule) => $this->asTenant($this->t['tenant'], fn () => LeadCounters::apply(Lead::query(), $rule, LeadCounters::timezoneFor($this->t['admin']))->pluck('uuid')->all());

        $this->assertSame([$past->uuid], $ids('overdue'));
        $this->assertSame([$later->uuid], $ids('due_later_today'), 'only what is still ahead today');
        $this->assertEqualsCanonicalizing([$past->uuid, $later->uuid], $ids('due_today'), 'the Leads chip keeps counting what is already past');
        $this->assertNotContains($tomorrow->uuid, $ids('due_today'));

        $board = $this->day()['counts'];
        $this->assertSame(1, $board['overdue']);
        $this->assertSame(1, $board['today']);
        $this->assertCount(2, $this->day()['items'], 'one row per lead, no lead on both lists');
    }

    public function test_only_my_own_leads_appear_even_for_a_manager_who_sees_all(): void
    {
        $theirs = $this->makeUser($this->t['tenant'], Role::Sales);
        $other = $this->lead(['assigned_to' => $theirs->id], now()->subMinutes(40));
        $mine = $this->lead(createdAt: now()->subMinutes(40));

        $ids = collect($this->day()['items'])->pluck('id');

        $this->assertTrue($ids->contains($mine->uuid));
        $this->assertFalse($ids->contains($other->uuid), 'a colleague\'s lead is on their day, not on mine');
    }

    public function test_another_workspace_never_appears_in_my_day_or_my_team(): void
    {
        $other = $this->provisionTenant('Other Day Co');
        $this->asTenant($other['tenant'], fn () => Lead::create([
            'full_name' => 'عميل شركة أخرى', 'phone_normalized' => '+9665009'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $other['admin']->id,
        ]));
        $this->lead(createdAt: now()->subHour());

        $day = $this->day();
        $this->assertCount(1, $day['items']);
        $this->assertNotContains('عميل شركة أخرى', collect($day['items'])->pluck('name')->all());

        $team = $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day/team')->assertOk()->json('data');
        $this->assertSame(1, $team['totals']['open']);
        $this->assertSame([$this->t['admin']->uuid], collect($team['reps'])->pluck('id')->all());
    }

    public function test_the_team_board_shows_each_persons_queue_health_and_only_to_those_who_see_all(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->lead(['assigned_to' => $rep->id], now()->subHours(2));
        $this->lead(['assigned_to' => $rep->id, 'status' => 'contacted', 'first_contact_at' => now()->subDay(), 'last_customer_message_at' => now()->subHour()]);
        $this->lead(createdAt: now()->subMinutes(1));

        $team = $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day/team')->assertOk()->json('data');
        $row = collect($team['reps'])->firstWhere('id', $rep->uuid);

        $this->assertSame(['open' => 2, 'late' => 1, 'no_touch' => 1, 'waiting' => 1], collect($row)->only(['open', 'late', 'no_touch', 'waiting'])->all());
        $this->assertSame($rep->uuid, $team['reps'][0]['id'], 'the person with the most late leads comes first');

        // The number links to a list: it counts the same leads.
        $list = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads?view=reply_waiting&assigned_to[]={$rep->uuid}")->assertOk()->json('data');
        $this->assertCount($row['waiting'], $list);

        $this->actingAs($rep)->getJson('/api/v1/my-day/team')->assertForbidden();
        $this->actingAs($rep)->getJson('/api/v1/my-day')->assertOk();
    }

    public function test_snooze_presets_are_worked_out_in_the_workspaces_clock(): void
    {
        $presets = $this->day()['snooze'];

        $this->assertEqualsWithDelta(3600, now()->diffInSeconds(Carbon::parse($presets['hour'])), 5);
        $this->assertTrue(Carbon::parse($presets['tonight'])->gt(now()));
        $this->assertTrue(Carbon::parse($presets['tomorrow'])->gt(Carbon::parse($presets['tonight'])));
    }

    public function test_recording_an_outcome_closes_the_overdue_reminder_and_books_the_next_one(): void
    {
        Event::fake([LeadOutcomeRecorded::class]);
        $lead = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(2)]);
        $old = $this->followUp($lead, now()->subHours(4));
        $next = now()->addDays(2)->startOfSecond();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/work/outcome', [
            'lead_id' => $lead->uuid, 'outcome' => 'call_later', 'follow_up_at' => $next->toIso8601String(),
        ])->assertOk();

        $this->assertSame(FollowUp::PENDING, $old->fresh()->status);
        $this->assertTrue($old->fresh()->due_at->equalTo($next), 'the chosen time moves the one open reminder');

        // Without a chosen time the called-back reminder is done and a new one is booked.
        $again = $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subDays(2)]);
        $overdue = $this->followUp($again, now()->subHours(4));

        $this->actingAs($this->t['admin'])->postJson('/api/v1/work/outcome', ['lead_id' => $again->uuid, 'outcome' => 'no_answer'])->assertOk();

        $this->assertSame(FollowUp::COMPLETED, $overdue->fresh()->status);
        $this->assertSame(1, FollowUp::where('lead_id', $again->id)->where('status', FollowUp::PENDING)->count());
        $this->assertNull(LeadCounters::apply(Lead::query()->whereKey($again->id), 'overdue')->first(), 'the answered call no longer leaves the lead overdue');
    }
}
