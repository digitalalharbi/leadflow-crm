<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\AutomationActionLog;
use App\Models\Lead;
use App\Support\WorkspaceDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The screen that says what needs a person right now.
 *
 * Three promises. It lists only what is actually wrong — a zero is not a row.
 * It recommends the same lead the work queue would open. And it shows a rep
 * their own world, not their colleagues'.
 */
class CommandCenterTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Command Co');
        $this->t['tenant']->settings->forceFill(['first_contact_target_minutes' => 30])->save();
    }

    private function lead(array $attributes = [], int $ageMinutes = 1): Lead
    {
        return $this->asTenant($this->t['tenant'], function () use ($attributes, $ageMinutes) {
            $lead = Lead::create(array_merge([
                'full_name' => 'عميل '.random_int(100, 999),
                'phone_normalized' => '+9665000'.self::uniqueDigits(5),
                'status' => 'new',
                'assigned_to' => $this->t['admin']->id,
            ], $attributes));

            $lead->forceFill(['created_at' => now()->subMinutes($ageMinutes)])->saveQuietly();

            return $lead->fresh();
        });
    }

    private function command($as = null)
    {
        return $this->actingAs($as ?? $this->t['admin'])->getJson('/api/v1/dashboard/command');
    }

    private function keys($response): array
    {
        return collect($response->json('data.attention'))->pluck('key')->all();
    }

    public function test_a_quiet_workspace_lists_nothing(): void
    {
        $this->lead(['status' => 'contacted', 'first_contact_at' => now()], ageMinutes: 5);

        $response = $this->command()->assertOk();

        $this->assertSame([], $response->json('data.attention'));
    }

    public function test_a_lead_past_the_first_contact_target_is_critical(): void
    {
        $this->lead(ageMinutes: 90);

        $row = collect($this->command()->json('data.attention'))->firstWhere('key', 'sla_breached');

        $this->assertSame(1, $row['count']);
        $this->assertSame('critical', $row['severity']);
        $this->assertSame(30, $row['minutes']);
    }

    public function test_a_lead_inside_the_target_is_not_flagged(): void
    {
        $this->lead(ageMinutes: 5);

        $this->assertNotContains('sla_breached', $this->keys($this->command()));
    }

    public function test_overdue_follow_ups_and_hot_leads_are_counted(): void
    {
        $this->lead(['status' => 'contacted', 'first_contact_at' => now(), 'next_follow_up_at' => now()->subDay()]);
        $this->lead(['status' => 'contacted', 'first_contact_at' => now(), 'temperature' => 'hot']);

        $keys = $this->keys($this->command());

        $this->assertContains('overdue_follow_ups', $keys);
        $this->assertContains('hot', $keys);
    }

    public function test_closed_leads_never_need_attention(): void
    {
        $this->lead(['status' => 'won', 'temperature' => 'hot'], ageMinutes: 500);
        $this->lead(['status' => 'lost'], ageMinutes: 500);

        $this->assertSame([], $this->command()->json('data.attention'));
    }

    public function test_the_recommendation_is_the_lead_the_work_queue_would_open(): void
    {
        $this->lead(['score' => 10], ageMinutes: 5);
        $urgent = $this->lead(['score' => 90], ageMinutes: 300);

        $queue = $this->actingAs($this->t['admin'])->getJson('/api/v1/work/next')->json('data.lead.id');
        $recommended = $this->command()->json('data.recommended.0');

        $this->assertSame($queue, $recommended['id']);
        $this->assertSame($urgent->uuid, $recommended['id']);
        $this->assertNotEmpty($recommended['reason']);
    }

    public function test_at_most_five_are_recommended(): void
    {
        foreach (range(1, 8) as $i) {
            $this->lead(ageMinutes: 100 + $i);
        }

        $this->assertCount(5, $this->command()->json('data.recommended'));
    }

    public function test_failed_automation_steps_count_only_for_the_last_week(): void
    {
        $lead = $this->lead();

        $this->asTenant($this->t['tenant'], function () use ($lead) {
            AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'auto', 'result' => 'failed', 'happened_at' => now()]);
            $old = AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'auto', 'result' => 'failed', 'happened_at' => now()->subDays(20)]);
            $old->forceFill(['created_at' => now()->subDays(20)])->saveQuietly();
        });

        $row = collect($this->command()->json('data.attention'))->firstWhere('key', 'automation_failures');

        $this->assertSame(1, $row['count']);
    }

    /**
     * The card's number is the length of the list its link opens: the three rows that count things other than leads
     * are counted by the very query their page lists, and the link carries the same filters.
     */
    public function test_the_automation_and_visit_cards_equal_the_lists_they_open(): void
    {
        $lead = $this->lead(['status' => 'contacted', 'first_contact_at' => now()]);

        $this->asTenant($this->t['tenant'], function () use ($lead) {
            foreach (['failed', 'failed'] as $result) {
                AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'auto', 'result' => $result, 'happened_at' => now()]);
            }
            // A recommendation nobody answered, one already answered, and one from last month.
            AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'recommend', 'result' => 'needs_human', 'action' => ['type' => 'send_message'], 'happened_at' => now()]);
            AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'recommend', 'result' => 'needs_human', 'action' => ['type' => 'send_message'], 'decided_at' => now(), 'happened_at' => now()]);
            $old = AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'recommend', 'result' => 'needs_human', 'action' => ['type' => 'send_message'], 'happened_at' => now()->subDays(30)]);
            $old->forceFill(['created_at' => now()->subDays(30)])->saveQuietly();

            // Done with no outcome, and booked with the time passed: both need a result. A future one does not.
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $this->t['admin']->id, 'scheduled_at' => now()->subDay(), 'status' => 'completed']);
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $this->t['admin']->id, 'scheduled_at' => now()->subHours(3), 'status' => 'confirmed']);
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $this->t['admin']->id, 'scheduled_at' => now()->addDay(), 'status' => 'confirmed']);
        });

        $rows = collect($this->command()->json('data.attention'))->keyBy('key');

        foreach (['automation_failures', 'automation_decisions'] as $key) {
            parse_str((string) parse_url($rows[$key]['href'], PHP_URL_QUERY), $query);
            unset($query['tab']);
            $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/automation/history?'.http_build_query($query))->assertOk();
            $this->assertSame($rows[$key]['count'], $list->json('data.meta.total'), $key);
        }
        $this->assertSame(2, $rows['automation_failures']['count']);
        $this->assertSame(1, $rows['automation_decisions']['count']);

        parse_str((string) parse_url($rows['appointments_awaiting_outcome']['href'], PHP_URL_QUERY), $query);
        $visits = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments?'.http_build_query($query))->assertOk();
        $this->assertSame($rows['appointments_awaiting_outcome']['count'], $visits->json('meta.total'));
        $this->assertSame(2, $rows['appointments_awaiting_outcome']['count']);

        $summary = $this->actingAs($this->t['admin'])->getJson('/api/v1/appointments/summary')->assertOk();
        $this->assertSame(2, $summary->json('data.buckets.needs_result'));
    }

    public function test_another_workspaces_steps_and_visits_never_reach_these_cards(): void
    {
        $other = $this->provisionTenant('Elsewhere Two');
        $this->asTenant($other['tenant'], function () use ($other) {
            $lead = Lead::create(['full_name' => 'غريب', 'phone_normalized' => '+966500000077', 'status' => 'contacted', 'assigned_to' => $other['admin']->id]);
            AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => 'send_message', 'mode' => 'auto', 'result' => 'failed', 'happened_at' => now()]);
            Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $other['admin']->id, 'scheduled_at' => now()->subDay(), 'status' => 'confirmed']);
        });

        $keys = $this->keys($this->command());

        $this->assertNotContains('automation_failures', $keys);
        $this->assertNotContains('appointments_awaiting_outcome', $keys);
    }

    public function test_the_home_gauge_not_contacted_number_equals_the_list_it_opens_for_the_same_period(): void
    {
        // Two in the period with no attempt, one outside it, one already attempted: the number and the list agree on two.
        $this->lead(['status' => 'new'], ageMinutes: 60);
        $this->lead(['status' => 'new'], ageMinutes: 90);
        $this->lead(['status' => 'new'], ageMinutes: 60 * 24 * 40);
        $this->lead(['status' => 'contacted', 'first_contact_at' => now()->subMinutes(30)], ageMinutes: 120)->forceFill(['first_attempt_at' => now()->subMinutes(30)])->saveQuietly();

        $from = now()->subDays(30)->toDateString();
        $dashboard = $this->actingAs($this->t['admin'])->getJson('/api/v1/dashboard?date_from='.$from)->assertOk();
        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?contact=unattempted&date_from='.$from)->assertOk();

        $this->assertSame(2, $dashboard->json('data.response_time.uncontacted'));
        $this->assertSame($dashboard->json('data.response_time.uncontacted'), $list->json('meta.total'));
    }

    public function test_the_manager_center_lookups_carry_the_workspace_so_the_indexes_are_used(): void
    {
        // Without tenant_id each correlated lookup scans a whole child-table index (36 s at 36k leads); the predicate is also an isolation belt.
        $source = file_get_contents(base_path('app/Domain/Analytics/ManagerCenter.php'));

        $this->assertSame(substr_count($source, 'lead_id = leads.id'), substr_count($source, 'tenant_id = leads.tenant_id and'));
    }

    public function test_todays_appointments_are_listed_in_order(): void
    {
        $lead = $this->lead(['status' => 'contacted', 'first_contact_at' => now()]);

        // The first and last minutes of the workspace's own day, not the server's.
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            foreach ([[WorkspaceDay::end()->subMinutes(5), 'مساءً'], [WorkspaceDay::start()->addMinutes(5), 'صباحًا']] as [$at, $where]) {
                Appointment::create([
                    'lead_id' => $lead->id, 'assigned_to' => $this->t['admin']->id,
                    'scheduled_at' => $at, 'status' => 'scheduled', 'location' => $where,
                ]);
            }
        });

        $places = collect($this->command()->json('data.appointments_today'))->pluck('location')->all();

        $this->assertSame(['صباحًا', 'مساءً'], $places);
    }

    public function test_a_rep_sees_their_own_world_only(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $other = $this->makeUser($this->t['tenant'], Role::Sales);

        $this->lead(['assigned_to' => $other->id], ageMinutes: 300);
        $mine = $this->lead(['assigned_to' => $rep->id], ageMinutes: 300);

        $response = $this->command($rep)->assertOk();

        $this->assertSame([$mine->uuid], collect($response->json('data.recommended'))->pluck('id')->all());
        // The league table of colleagues' backlogs is for people who see everyone.
        $this->assertSame([], $response->json('data.workload'));
        $this->assertNotContains('unassigned', $this->keys($response));
    }

    public function test_a_manager_sees_who_is_carrying_what(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->lead(['assigned_to' => $rep->id, 'status' => 'contacted', 'first_contact_at' => now(), 'temperature' => 'hot']);
        $this->lead(['assigned_to' => $rep->id, 'status' => 'contacted', 'first_contact_at' => now()]);

        $row = collect($this->command()->json('data.workload'))->firstWhere('id', $rep->uuid);

        $this->assertSame(2, $row['open']);
        $this->assertSame(1, $row['hot']);
    }

    public function test_one_workspace_never_sees_anothers(): void
    {
        $other = $this->provisionTenant('Elsewhere');
        $this->asTenant($other['tenant'], fn () => Lead::create([
            'full_name' => 'غريب', 'phone_normalized' => '+966500000001', 'status' => 'new',
        ]));

        $response = $this->command()->assertOk();

        $this->assertSame(0, $response->json('data.open_leads'));
        $this->assertSame([], $response->json('data.recommended'));
    }

    /**
     * The work stock is what is open now; the period filter describes what arrived. A lead that arrived 90 days ago and
     * is still waiting is in the queue whatever dates the home screen is looking at.
     */
    public function test_the_work_stock_does_not_follow_the_period_filter(): void
    {
        $this->lead(ageMinutes: 90);

        $plain = $this->command()->json('data');
        $filtered = $this->actingAs($this->t['admin'])
            ->getJson('/api/v1/dashboard/command?date_from='.now()->addDays(30)->toDateString().'&date_to='.now()->addDays(40)->toDateString())
            ->assertOk()->json('data');

        $this->assertSame(1, $plain['open_leads']);
        $this->assertSame($plain['open_leads'], $filtered['open_leads']);
        $this->assertSame($plain['attention'], $filtered['attention']);
    }

    public function test_the_customer_who_has_waited_longest_is_recommended_even_in_a_crowded_workspace(): void
    {
        // Forty-five customers who sort ahead of him in SQL (a follow-up date, a better score) and one who has
        // waited the longest with neither. The old forty-row window never reached him.
        foreach (range(1, 45) as $i) {
            $this->lead(['score' => 90, 'next_follow_up_at' => now()->subMinutes(10 + $i)], 120);
        }
        $oldest = $this->lead(['full_name' => 'الأطول انتظارًا', 'score' => 1, 'next_follow_up_at' => null], 60 * 24 * 9);

        $names = collect($this->command()->assertOk()->json('data.recommended'))->pluck('name');

        $this->assertSame('الأطول انتظارًا', $names->first(), $oldest->uuid);
    }

    public function test_the_recommendation_never_reaches_into_another_workspace(): void
    {
        $other = $this->provisionTenant('Other Co');
        $this->asTenant($other['tenant'], function () use ($other) {
            $lead = Lead::create(['full_name' => 'عميل غريب', 'phone_normalized' => '+9665009'.self::uniqueDigits(4), 'status' => 'new', 'assigned_to' => $other['admin']->id]);
            $lead->forceFill(['created_at' => now()->subDays(30)])->saveQuietly();
        });
        $this->lead(['full_name' => 'عميلنا'], 90);

        $names = collect($this->command()->assertOk()->json('data.recommended'))->pluck('name');

        $this->assertTrue($names->contains('عميلنا'));
        $this->assertFalse($names->contains('عميل غريب'));
    }
}
