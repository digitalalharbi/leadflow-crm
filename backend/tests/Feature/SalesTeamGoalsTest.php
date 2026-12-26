<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A goal can belong to a team: counted from its members' wins, visible to a manager and the members, and walled per workspace. */
class SalesTeamGoalsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function rep(array $t): User
    {
        return $this->asTenant($t['tenant'], fn () => User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => 'sales', 'is_active' => true]));
    }

    private function won(array $t, int $owner): void
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (42000000 + $this->n), 8, '0', STR_PAD_LEFT), 'assigned_to' => $owner]));
        DB::table('leads')->where('id', $lead->id)->update(['status' => 'won', 'first_contact_at' => now()->subDays(40), 'won_at' => now()->startOfMonth()->addHours(3), 'deal_value_minor' => 1000000]);
    }

    public function test_a_team_goal_counts_only_its_members_and_members_see_it_outsiders_do_not(): void
    {
        $t = $this->provisionTenant('Team Co');
        [$in1, $in2, $out] = [$this->rep($t), $this->rep($t), $this->rep($t)];
        $this->won($t, $in1->id);
        $this->won($t, $in2->id);
        $this->won($t, $out->id);

        $team = $this->actingAs($t['admin'])->postJson('/api/v1/sales/teams', ['name' => 'فريق الرياض', 'members' => [$in1->uuid, $in2->uuid]])
            ->assertCreated()->json('data');
        $month = now()->format('Y-m');
        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'team' => $team['id'], 'target' => 4])->assertOk();
        // The workspace's own goal for the same month and metric is a different row.
        $this->actingAs($t['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'target' => 10])->assertOk();

        $goals = collect($this->actingAs($t['admin'])->getJson('/api/v1/sales/goals?period='.$month)->assertOk()->json('data.goals'));
        $this->assertSame(2, $goals->count());
        $this->assertSame(2, $goals->firstWhere('team.id', $team['id'])['achieved']);
        $this->assertSame(3, $goals->firstWhere('team', null)['achieved']);

        $this->actingAs($in1)->getJson('/api/v1/sales/goals?period='.$month)->assertOk()->assertJsonCount(1, 'data.goals');
        $this->actingAs($out)->getJson('/api/v1/sales/goals?period='.$month)->assertOk()->assertJsonCount(0, 'data.goals');
        $this->actingAs($out)->getJson('/api/v1/sales/teams')->assertOk()->assertJsonCount(0, 'data.teams');
        $this->actingAs($in1)->postJson('/api/v1/sales/teams', ['name' => 'x'])->assertForbidden();
    }

    public function test_another_workspace_can_neither_see_nor_use_a_team_nor_add_its_people(): void
    {
        $a = $this->provisionTenant('Team A');
        $b = $this->provisionTenant('Team B');
        $inA = $this->rep($a);
        $inB = $this->rep($b);

        $team = $this->actingAs($a['admin'])->postJson('/api/v1/sales/teams', ['name' => 'A team', 'members' => [$inA->uuid]])->assertCreated()->json('data');

        $this->actingAs($b['admin'])->getJson('/api/v1/sales/teams')->assertOk()->assertJsonCount(0, 'data.teams');
        $this->actingAs($b['admin'])->putJson('/api/v1/sales/teams/'.$team['id'], ['name' => 'stolen'])->assertNotFound();
        $this->actingAs($b['admin'])->putJson('/api/v1/sales/goals', ['period' => now()->format('Y-m'), 'metric' => 'won', 'team' => $team['id'], 'target' => 3])->assertStatus(422);

        // A team cannot take a person from another workspace, and a person and a team cannot both own one goal.
        $this->actingAs($a['admin'])->putJson('/api/v1/sales/teams/'.$team['id'], ['name' => 'A team', 'members' => [$inA->uuid, $inB->uuid]])->assertStatus(422);
        $this->actingAs($a['admin'])->putJson('/api/v1/sales/goals', ['period' => now()->format('Y-m'), 'metric' => 'won', 'team' => $team['id'], 'user' => $inA->uuid, 'target' => 3])->assertStatus(422);
        $this->assertSame(0, DB::table('sales_team_members')->where('user_id', $inB->id)->count());
    }
}
