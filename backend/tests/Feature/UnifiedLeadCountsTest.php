<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One business number, one definition.
 *
 * "First contact overdue", "overdue follow-ups", "hot" and "needs a person" used to be counted in
 * seven places with seven predicates, so two cards on the same screen disagreed and neither
 * matched the list behind it. They now come from App\Domain\Leads\LeadCounters. This seeds one
 * workspace with every awkward case (nurtured leads, imported history, closed leads that still
 * carry a follow-up date, a hot lead that was lost) and asserts that every endpoint reports the
 * same figure, that the figure equals the length of the Leads list it links to, that the dashboard
 * filters are honoured, and that another workspace's leads never count.
 *
 * Tenant isolation: test_another_workspaces_leads_never_count_on_any_screen proves a second
 * workspace full of qualifying leads moves none of the first workspace's numbers.
 */
class UnifiedLeadCountsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Counts A');
        $this->b = $this->provisionTenant('Counts B');
        $this->a['tenant']->settings->forceFill(['first_contact_target_minutes' => 30])->save();
        $this->b['tenant']->settings->forceFill(['first_contact_target_minutes' => 30])->save();
    }

    private function lead(array $t, array $attributes = [], int $ageMinutes = 1): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $attributes, $ageMinutes) {
            $lead = (new Lead)->forceFill(array_merge([
                'full_name' => 'عميل '.random_int(100, 999),
                'phone_normalized' => '+9665'.random_int(10000000, 99999999),
                'status' => 'contacted',
                'first_contact_at' => now(),
                'assigned_to' => $t['admin']->id,
            ], $attributes));
            $lead->save();

            $lead->forceFill(['created_at' => now()->subMinutes($ageMinutes)])->saveQuietly();

            return $lead->fresh();
        });
    }

    /** The awkward workspace. Returns nothing; the expectations below are written from it. */
    private function seedAwkwardWorkspace(array $t): void
    {
        // First contact overdue, hot, and still being nurtured by automation: counted once, everywhere.
        $this->lead($t, ['status' => 'new', 'first_contact_at' => null, 'temperature' => 'hot', 'automation_state' => Lead::AUTOMATION_NURTURING], 90);
        // New and untouched, but inside the target: uncontacted, not overdue.
        $this->lead($t, ['status' => 'new', 'first_contact_at' => null], 5);
        // Imported history: never a first-contact failure, never a response time.
        $this->lead($t, ['status' => 'new', 'first_contact_at' => null, 'history_imported_at' => now()->subDays(40)], 60 * 24 * 40);
        // An open lead with a follow-up promised yesterday, and hot.
        $this->lead($t, ['next_follow_up_at' => now()->subDay(), 'temperature' => 'hot']);
        // Closed leads that still carry the numbers: they count on no screen.
        $this->lead($t, ['status' => 'lost', 'next_follow_up_at' => now()->subDay(), 'temperature' => 'hot', 'is_priority' => true]);
        $this->lead($t, ['status' => 'invalid', 'next_follow_up_at' => now()->subDay(), 'temperature' => 'hot']);
        $this->lead($t, ['status' => 'no_response', 'temperature' => 'hot']);
        // Handed to a person by automation and not yet picked up.
        $this->lead($t, ['automation_state' => Lead::AUTOMATION_HANDED_OFF, 'handed_off_at' => now()->subHour(), 'last_contact_at' => null]);
    }

    private function data(string $url, ?array $t = null)
    {
        return $this->actingAs(($t ?? $this->a)['admin'])->getJson($url)->assertOk()->json('data');
    }

    private function listLength(string $query): int
    {
        return (int) $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?per_page=100&'.$query)->assertOk()->json('meta.total');
    }

    public function test_every_screen_reports_the_same_number_for_the_same_words(): void
    {
        $this->seedAwkwardWorkspace($this->a);

        $segments = $this->data('/api/v1/leads/segments');
        $dashboard = $this->data('/api/v1/dashboard');
        $command = collect($this->data('/api/v1/dashboard/command'));
        $attention = collect($command['attention'])->keyBy('key');
        $work = $this->data('/api/v1/work/summary');
        $manager = $this->data('/api/v1/dashboard/manager');
        $ops = $this->data('/api/v1/dashboard/ops');

        // First contact overdue: the nurtured lead only. Imported history, the lead inside the target
        // and closed leads are not.
        $this->assertSame(1, $segments['awaiting_contact']);
        $this->assertSame(1, $dashboard['today']['awaiting_first_contact']);
        $this->assertSame(1, $attention['sla_breached']['count']);
        $this->assertSame(1, $work['overdue_first_contact']);
        $this->assertSame(1, $manager['sla']['breached_first_contact']);

        // Overdue follow-ups: one open lead, never the lost or invalid ones.
        $this->assertSame(1, $segments['overdue']);
        $this->assertSame(1, $attention['overdue_follow_ups']['count']);
        $this->assertSame(1, $work['overdue_follow_ups']);
        $this->assertSame(1, $manager['sla']['overdue_follow_ups']);
        $this->assertSame(1, $manager['kpis']['overdue_follow_ups']);

        // Hot: two open leads. The lost, invalid and no-response ones are not hot work.
        $this->assertSame(2, $segments['hot']);
        $this->assertSame(2, $dashboard['summary']['hot_leads']);
        $this->assertSame(2, $attention['hot']['count']);
        $this->assertSame(2, $work['hot']);
        $this->assertSame(2, $ops['answers']['hot']);
        $this->assertSame(2, collect($manager['temperature'])->firstWhere('key', 'hot')['count']);

        // The pipeline's per-stage hot numbers add up to the same two: a lost lead keeps its temperature, never its
        // place in the hot count.
        $stages = collect($this->data('/api/v1/pipeline/overview')['stages']);
        $this->assertSame(2, (int) $stages->sum('hot'));
        $this->assertSame(0, (int) $stages->firstWhere('status', 'lost')['hot']);

        // Uncontacted: the nurtured lead and the one inside the target; never imported history.
        $this->assertSame(2, $segments['uncontacted']);
        $this->assertSame(2, $work['uncontacted']);

        // Needs a person: the handed-off lead.
        $this->assertSame(1, $segments['needs_human']);
        $this->assertSame(1, $ops['answers']['needs_human']);

        // Leads that owe a call: the overdue first contact and the overdue follow-up.
        $this->assertSame(2, $segments['needs_follow_up']);
        $this->assertSame(2, $ops['answers']['needs_follow_up']);
    }

    public function test_a_number_is_the_length_of_the_list_it_links_to(): void
    {
        $this->seedAwkwardWorkspace($this->a);

        $segments = $this->data('/api/v1/leads/segments');

        foreach (['hot', 'awaiting_contact', 'overdue', 'uncontacted', 'needs_human', 'needs_follow_up', 'priority', 'unassigned', 'replied'] as $view) {
            $this->assertSame($segments[$view], $this->listLength("view={$view}"), "list for view={$view}");
        }

        // The legacy query parameters and the named views are one rule.
        $this->assertSame($segments['awaiting_contact'], $this->listLength('awaiting_contact=1'));
        $this->assertSame($segments['overdue'], $this->listLength('overdue=1'));
        $this->assertSame($segments['hot'], $this->listLength('temperature[]=hot&open=1'));

        // Every link the command centre writes opens a list of the length it shows.
        foreach ($this->data('/api/v1/dashboard/command')['attention'] as $row) {
            if (! str_starts_with($row['href'], '/leads?')) {
                continue;
            }

            $this->assertSame($row['count'], $this->listLength(substr($row['href'], strlen('/leads?'))), $row['key']);
        }
    }

    public function test_imported_history_is_not_a_response_time(): void
    {
        $this->lead($this->a, ['first_contact_at' => now()->subMinutes(55), 'first_attempt_at' => now()->subMinutes(55)], 60);
        // Created an hour ago, "contacted" two months ago: a 60-day response time if it were counted.
        $this->lead($this->a, ['first_contact_at' => now()->subDays(60), 'history_imported_at' => now()->subDays(60)], 50);

        $sla = $this->data('/api/v1/dashboard/manager')['sla'];

        // Only the live lead is in the compliance ring.
        $this->assertSame(1, $sla['compliance']['total']);
        $this->assertSame(1, $sla['compliance']['within']);

        $response = $this->data('/api/v1/dashboard')['response_time'];
        $this->assertSame(1, $response['contacted']);
    }

    public function test_the_dashboard_filters_are_honoured_by_the_counts(): void
    {
        $this->seedAwkwardWorkspace($this->a);
        $project = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'برج']));
        $this->asTenant($this->a['tenant'], fn () => Lead::query()->where('temperature', 'hot')->where('status', 'new')->update(['project_id' => $project->id]));

        $filtered = $this->data('/api/v1/dashboard?project_id='.$project->uuid);

        $this->assertSame(1, $filtered['summary']['hot_leads']);
        $this->assertSame(1, $filtered['today']['awaiting_first_contact']);
        $this->assertCount(1, $filtered['hot_leads']);

        // A date range that excludes everything excludes every count. Two days on: between midnight and 03:00 in Riyadh, UTC's tomorrow is today.
        $none = $this->data('/api/v1/dashboard?date_from='.now()->addDays(2)->toDateString());
        $this->assertSame(0, $none['summary']['hot_leads']);
        $this->assertNull($none['summary']['conversion_rate']);
    }

    public function test_another_workspaces_leads_never_count_on_any_screen(): void
    {
        $this->seedAwkwardWorkspace($this->a);
        $before = [
            $this->data('/api/v1/leads/segments'),
            $this->data('/api/v1/dashboard/command')['attention_leads'],
            $this->data('/api/v1/work/summary'),
            $this->data('/api/v1/dashboard/ops')['answers']['hot'],
        ];

        // Workspace B holds twice as many qualifying leads of every kind.
        $this->seedAwkwardWorkspace($this->b);
        $this->seedAwkwardWorkspace($this->b);

        $after = [
            $this->data('/api/v1/leads/segments'),
            $this->data('/api/v1/dashboard/command')['attention_leads'],
            $this->data('/api/v1/work/summary'),
            $this->data('/api/v1/dashboard/ops')['answers']['hot'],
        ];

        $this->assertSame($before, $after);
        $this->assertSame(8, $after[0]['all']);
        $this->assertSame(16, $this->data('/api/v1/leads/segments', $this->b)['all']);
    }

    public function test_the_command_centre_headline_counts_each_lead_once(): void
    {
        $this->seedAwkwardWorkspace($this->a);

        $command = $this->data('/api/v1/dashboard/command');
        $sumOfRows = collect($command['attention'])->whereIn('key', ['priority', 'sla_breached', 'overdue_follow_ups', 'stalled', 'wrong_fit', 'hot', 'unassigned'])->sum('count');

        // Three distinct leads: first contact overdue and hot; overdue follow-up and hot; and the imported one
        // that has sat untouched for forty days (stalled). The rows add up to five because two leads sit on two rows.
        $this->assertSame(3, $command['attention_leads']);
        $this->assertGreaterThan($command['attention_leads'], $sumOfRows);
    }
}
