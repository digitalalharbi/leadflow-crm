<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadFunnel;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesGoalsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function won(array $t, int $owner, int $valueMinor, string $wonAt): void
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (41000000 + $this->n), 8, '0', STR_PAD_LEFT), 'assigned_to' => $owner]));
        DB::table('leads')->where('id', $lead->id)->update(['status' => 'won', 'first_contact_at' => now()->subDays(40), 'won_at' => $wonAt, 'deal_value_minor' => $valueMinor]);
    }

    private function rep(array $t): User
    {
        return $this->asTenant($t['tenant'], fn () => User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => 'sales', 'is_active' => true]));
    }

    public function test_a_goal_counts_what_was_won_in_the_month_for_that_person_and_for_the_team(): void
    {
        $t = $this->provisionTenant('Goals Co');
        $rep = $this->rep($t);
        $month = now()->format('Y-m');
        $in = now()->startOfMonth()->addHours(5)->toDateTimeString();
        $this->won($t, $rep->id, 50000000, $in);
        $this->won($t, $rep->id, 30000000, $in);
        $this->won($t, $t['admin']->id, 20000000, $in);
        $this->won($t, $rep->id, 99900000, now()->subMonths(2)->toDateTimeString());

        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $rep->uuid, 'target' => 4])->assertOk();
        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'revenue', 'target' => 1000000])->assertOk();

        $goals = collect($this->actingAs($t['admin'])->getJson('/api/v1/sales/goals?period='.$month)->assertOk()->json('data.goals'));
        $person = $goals->firstWhere('metric', 'won');
        $team = $goals->firstWhere('metric', 'revenue');

        $this->assertSame(2, $person['achieved']);
        $this->assertEquals(50.0, $person['percent']);
        $this->assertSame(2, $person['remaining']);
        $this->assertSame($rep->uuid, $person['user']['id']);
        $this->assertNull($team['user']);
        $this->assertSame(1000000, $team['achieved']);

        // Setting the same goal again changes it; it never makes a second one.
        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $rep->uuid, 'target' => 6])->assertOk();
        $this->assertSame(2, DB::table('sales_goals')->where('tenant_id', $t['tenant']->id)->count());
    }

    public function test_a_rep_reads_only_their_own_goal_sets_none_and_another_workspace_sees_nothing(): void
    {
        $a = $this->provisionTenant('Goals A');
        $b = $this->provisionTenant('Goals B');
        $rep = $this->rep($a);
        $other = $this->rep($a);
        $month = now()->format('Y-m');

        $this->actingAs($a['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $rep->uuid, 'target' => 3])->assertOk();
        $this->actingAs($a['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $other->uuid, 'target' => 9])->assertOk();
        $this->actingAs($a['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'target' => 12])->assertOk();

        $mine = $this->actingAs($rep)->getJson('/api/v1/sales/goals')->assertOk()->json('data.goals');
        $this->assertCount(1, $mine);
        $this->assertSame(3, $mine[0]['target']);

        $this->actingAs($rep)->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $rep->uuid, 'target' => 99])->assertForbidden();

        $this->actingAs($b['admin'])->getJson('/api/v1/sales/goals')->assertOk()->assertJsonCount(0, 'data.goals');
        // Another workspace's person cannot be given a goal, and its goal cannot be removed from here.
        $this->actingAs($b['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $rep->uuid, 'target' => 5])->assertStatus(422);
        $goalId = DB::table('sales_goals')->where('tenant_id', $a['tenant']->id)->value('uuid');
        $this->actingAs($b['admin'])->deleteJson('/api/v1/sales/goals/'.$goalId)->assertNotFound();
        $this->assertSame(3, DB::table('sales_goals')->count());
    }

    public function test_a_bad_period_metric_or_target_is_refused(): void
    {
        $t = $this->provisionTenant('Goals Bad');

        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => '2026-13', 'metric' => 'won', 'target' => 1])->assertStatus(422);
        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => '2026-12', 'metric' => 'calls', 'target' => 1])->assertStatus(422);
        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => '2026-12', 'metric' => 'won', 'target' => 0])->assertStatus(422);
    }

    public function test_an_opportunity_is_one_definition_and_its_count_equals_the_list_it_opens(): void
    {
        $a = $this->provisionTenant('Opp A');
        $b = $this->provisionTenant('Opp B');
        $this->won($a, $a['admin']->id, 100, now()->toDateTimeString());
        $this->won($b, $b['admin']->id, 100, now()->toDateTimeString());
        $this->asTenant($a['tenant'], function () {
            $q = Lead::create(['full_name' => 'مؤهل', 'phone_normalized' => '+96655'.str_pad((string) random_int(1, 9999999), 7, '0', STR_PAD_LEFT)]);
            DB::table('leads')->where('id', $q->id)->update(['status' => 'qualified', 'first_contact_at' => now()]);
            $l = Lead::create(['full_name' => 'خاسر', 'phone_normalized' => '+96656'.str_pad((string) random_int(1, 9999999), 7, '0', STR_PAD_LEFT)]);
            DB::table('leads')->where('id', $l->id)->update(['status' => 'lost', 'first_contact_at' => now(), 'qualification_status' => 'qualified']);
            Lead::create(['full_name' => 'جديد', 'phone_normalized' => '+96657'.str_pad((string) random_int(1, 9999999), 7, '0', STR_PAD_LEFT)]);
        });

        $counted = $this->asTenant($a['tenant'], fn () => (clone Lead::query())->whereRaw(LeadFunnel::stages()['opportunity'])->count());
        $this->assertSame(2, $counted); // the qualified one and the won one; not the lost, not the new
        $list = $this->actingAs($a['admin'])->getJson('/api/v1/leads?funnel=opportunity&per_page=50')->assertOk();
        $this->assertSame($counted, $list->json('meta.total') ?? count($list->json('data')));
    }
}
