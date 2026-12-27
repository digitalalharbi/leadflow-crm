<?php

namespace Tests\Feature;

use App\Domain\Automation\Thresholds;
use App\Domain\Leads\InterestSla;
use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «تجاوز مهلة الرد»: one rule in LeadCounters, the number on the card, the list it opens, and a lead's own clock
 * (InterestSla) all say the same thing, including a project's own window; another workspace changes nothing.
 */
class InterestLateCounterTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $raw, ?Project $project = null): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($t, $raw, $project) {
            $lead = Lead::create(['full_name' => 'سلمان', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'contacted', 'assigned_to' => $t['admin']->id, 'project_id' => $project?->id]);
            DB::table('leads')->where('id', $lead->id)->update($raw + ['created_at' => now()->subDays(2)]);

            return $lead->fresh();
        });
    }

    public function test_the_count_is_the_list_and_matches_each_leads_own_clock_with_two_workspaces(): void
    {
        $a = $this->provisionTenant('Late A');
        $b = $this->provisionTenant('Late B');
        $strict = $this->asTenant($a['tenant'], fn () => Project::create(['name' => 'صارم', 'automation_settings' => ['sla_hot_minutes' => 5]]));
        Thresholds::flush();

        $leads = [
            'late_hot' => $this->lead($a, ['interest_level' => 'hot', 'interest_level_changed_at' => now()->subMinutes(40)]),
            'hot_in_window' => $this->lead($a, ['interest_level' => 'hot', 'interest_level_changed_at' => now()->subMinutes(5)]),
            'strict_project_late' => $this->lead($a, ['interest_level' => 'hot', 'interest_level_changed_at' => now()->subMinutes(10)], $strict),
            'answered' => $this->lead($a, ['interest_level' => 'hot', 'interest_level_changed_at' => now()->subMinutes(60), 'last_contact_at' => now()->subMinutes(30)]),
            'wrote_again' => $this->lead($a, ['interest_level' => 'interested', 'interest_level_changed_at' => now()->subHours(5), 'last_customer_message_at' => now()->subMinutes(10), 'last_contact_at' => now()->subHours(3)]),
            'interested_late' => $this->lead($a, ['interest_level' => 'interested', 'interest_level_changed_at' => now()->subHours(3)]),
            'closed' => $this->lead($a, ['interest_level' => 'hot', 'interest_level_changed_at' => now()->subHours(3), 'status' => 'lost']),
            'cold' => $this->lead($a, ['interest_level' => 'cold', 'interest_level_changed_at' => now()->subDays(3)]),
        ];
        // Workspace B has the same shape of trouble; none of it may reach A.
        $this->lead($b, ['interest_level' => 'hot', 'interest_level_changed_at' => now()->subHours(9)]);
        $this->lead($b, ['interest_level' => 'reservation_ready', 'interest_level_changed_at' => now()->subHours(9)]);

        $expected = collect($leads)->filter(fn (Lead $l) => $this->asTenant($a['tenant'], fn () => InterestSla::for($l->fresh())['state'] ?? null) === 'breached')->keys()->sort()->values()->all();
        $this->assertSame(['interested_late', 'late_hot', 'strict_project_late'], $expected, 'the fixture itself drifted from the clock');

        $count = $this->asTenant($a['tenant'], fn () => LeadCounters::apply(Lead::query(), 'interest_late')->count());
        $this->assertSame(3, $count);

        $this->actingAs($a['admin']);
        $kpi = collect($this->getJson('/api/v1/kpis')->assertOk()->json('data.kpis'))->firstWhere('key', 'interest_late');
        $this->assertSame(3, $kpi['count']);
        $this->assertSame(3, (int) $this->getJson('/api/v1/leads?view=interest_late&per_page=100')->assertOk()->json('meta.total'));

        $this->actingAs($b['admin']);
        $this->assertSame(2, (int) $this->getJson('/api/v1/leads?view=interest_late&per_page=100')->assertOk()->json('meta.total'));
    }
}
