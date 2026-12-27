<?php

namespace Tests\Feature;

use App\Domain\Leads\Presence;
use App\Domain\Leads\WorkloadBalancer;
use App\Domain\Sla\SlaSweeper;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Observed presence, repeat hand-over, urgent weight and team ceilings. Every rule is off until its setting is set,
 * and each proof adds a second workspace that must change nothing.
 */
class PresenceCapacityRulesTest extends TestCase
{
    use RefreshDatabase;

    private function leads(array $t, User $user, int $count, array $extra = []): void
    {
        $this->asTenant($t['tenant'], function () use ($user, $count, $extra) {
            for ($i = 0; $i < $count; $i++) {
                Lead::create(array_merge([
                    'full_name' => 'عميل '.$i,
                    'phone_normalized' => '+9665'.self::uniqueDigits(8),
                    'status' => 'new',
                    'assigned_to' => $user->id,
                ], $extra));
            }
        });
    }

    public function test_a_request_marks_the_person_present_once_per_window_and_never_across_workspaces(): void
    {
        $a = $this->provisionTenant('Seen A');
        $b = $this->provisionTenant('Seen B');
        $rep = $this->makeUser($a['tenant']);
        $other = $this->makeUser($b['tenant']);

        $this->assertNull(Presence::at($rep));

        $this->actingAs($rep)->getJson('/api/v1/auth/me')->assertOk();
        $first = Presence::at($rep);
        $this->assertNotNull($first);
        $this->assertNull(Presence::at($other));

        $this->travel(2)->minutes();
        $this->actingAs($rep)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertTrue(Presence::at($rep)->equalTo($first), 'written again inside the window');

        $this->travel(6)->minutes();
        $this->actingAs($rep)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertTrue(Presence::at($rep)->gt($first));
    }

    public function test_the_least_loaded_rep_who_was_not_seen_is_passed_over_only_when_presence_is_on(): void
    {
        $a = $this->provisionTenant('Presence A');
        $b = $this->provisionTenant('Presence B');
        $here = $this->makeUser($a['tenant']);
        $gone = $this->makeUser($a['tenant']);
        $this->leads($a, $here, 3);
        $this->leads($a, $gone, 1);
        Cache::put('presence:'.$here->tenant_id.':'.$here->id, now()->subMinutes(3)->getTimestamp(), now()->addDay());
        Cache::put('presence:'.$gone->tenant_id.':'.$gone->id, now()->subHours(5)->getTimestamp(), now()->addDay());
        $balancer = app(WorkloadBalancer::class);

        // Off: the freer rep wins whether or not anyone saw them.
        $this->assertSame($gone->id, $balancer->pick($a['tenant'])?->id);

        $a['tenant']->settings->forceFill(['presence_idle_minutes' => 30])->save();
        $this->assertSame($here->id, $balancer->pick($a['tenant']->fresh())?->id);

        // Nobody seen: the whole pool stays, so a lead is never left with no owner.
        Cache::put('presence:'.$here->tenant_id.':'.$here->id, now()->subHours(9)->getTimestamp(), now()->addDay());
        $this->assertSame($gone->id, $balancer->pick($a['tenant']->fresh())?->id);

        // The setting belongs to one workspace: B has none.
        $this->assertNull($b['tenant']->fresh()->settings->presence_idle_minutes);
    }

    public function test_a_hot_lead_weighs_more_in_load_and_the_cap_when_the_workspace_says_so(): void
    {
        $a = $this->provisionTenant('Urgent A');
        $b = $this->provisionTenant('Urgent B');
        $rep = $this->makeUser($a['tenant']);
        $this->leads($a, $rep, 2);
        $this->leads($a, $rep, 2, ['temperature' => 'hot']);
        $repB = $this->makeUser($b['tenant']);
        $this->leads($b, $repB, 2, ['temperature' => 'hot']);
        $balancer = app(WorkloadBalancer::class);

        $this->assertSame(4, $balancer->openCounts($a['tenant'], [$rep->id])[$rep->id]);

        $a['tenant']->settings->forceFill(['urgent_load_weight' => 3])->save();
        $this->assertSame(8, $balancer->openCounts($a['tenant']->fresh(), [$rep->id])[$rep->id]);
        // Workspace B kept its own weight of one.
        $this->assertSame(2, $balancer->openCounts($b['tenant']->fresh(), [$repB->id])[$repB->id]);
    }

    public function test_a_team_at_its_ceiling_is_left_out_and_another_workspace_with_the_same_team_name_is_not(): void
    {
        $a = $this->provisionTenant('Team A');
        $b = $this->provisionTenant('Team B');
        $inA = $this->makeUser($a['tenant']);
        $inA->forceFill(['team' => 'الشمال'])->save();
        $freeA = $this->makeUser($a['tenant']);
        $inB = $this->makeUser($b['tenant']);
        $inB->forceFill(['team' => 'الشمال'])->save();
        $this->leads($a, $inA, 4);
        $this->leads($b, $inB, 4);
        $a['tenant']->settings->forceFill(['assignment_mode' => 'round_robin', 'team_capacity' => ['الشمال' => 4]])->save();
        $b['tenant']->settings->forceFill(['assignment_mode' => 'round_robin'])->save();

        $assignment = app(LeadAssignmentService::class);

        $this->assertSame($freeA->id, $assignment->pickAssignee($a['tenant']->fresh())?->id);

        // Only person left is on the full team: nobody, and the reason says why.
        $freeA->forceFill(['is_active' => false])->save();
        $this->assertNull($assignment->pickAssignee($a['tenant']->fresh()));
        $this->assertSame('at_capacity', $assignment->lastUnassignedReason());

        // B has no ceiling, so its team member is still assignable.
        $this->assertSame($inB->id, $assignment->pickAssignee($b['tenant']->fresh())?->id);
    }

    public function test_a_silent_lead_moves_again_only_after_a_full_interval_and_never_back_to_who_held_it(): void
    {
        Queue::fake();
        $a = $this->provisionTenant('Rounds A');
        $b = $this->provisionTenant('Rounds B');
        $r1 = $this->makeUser($a['tenant']);
        $r2 = $this->makeUser($a['tenant']);
        $r3 = $this->makeUser($a['tenant']);
        $a['tenant']->settings->forceFill(['assignment_mode' => 'round_robin', 'sla_reassign_after_minutes' => 60, 'sla_reassign_max' => 3])->save();
        $this->leads($b, $this->makeUser($b['tenant']), 1);   // another workspace's lead must stay untouched

        $lead = $this->asTenant($a['tenant'], function () use ($r1) {
            $lead = Lead::create(['full_name' => 'صامت', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $r1->id]);
            $lead->forceFill(['created_at' => now()->subMinutes(70)])->saveQuietly();

            return $lead;
        });
        $sweeper = app(SlaSweeper::class);

        $this->assertSame(1, $sweeper->sweep($a['tenant']->fresh())['reassigned']);
        $this->assertSame(1, $lead->fresh()->sla_reassign_count);
        $second = $lead->fresh()->assigned_to;
        $this->assertNotSame($r1->id, $second);

        // Straight away: the interval from the last hand-over has not passed.
        $this->assertSame(0, $sweeper->sweep($a['tenant']->fresh())['reassigned']);

        $this->travel(61)->minutes();
        $this->assertSame(1, $sweeper->sweep($a['tenant']->fresh())['reassigned']);
        $this->assertSame(2, $lead->fresh()->sla_reassign_count);
        $this->assertNotContains($lead->fresh()->assigned_to, [$r1->id, $second], 'went back to someone who already let it sit');

        // The ceiling is the setting: three rounds are allowed, the third finds nobody new, nothing moves.
        $this->travel(61)->minutes();
        $this->assertSame(0, $sweeper->sweep($a['tenant']->fresh())['reassigned']);
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->where('sla_reassign_count', '>', 0)->count());
        $this->assertNotNull($r2->id.$r3->id);
    }

    public function test_the_default_is_still_one_hand_over(): void
    {
        Queue::fake();
        $a = $this->provisionTenant('Once A');
        $r1 = $this->makeUser($a['tenant']);
        $this->makeUser($a['tenant']);
        $this->makeUser($a['tenant']);
        $a['tenant']->settings->forceFill(['assignment_mode' => 'round_robin', 'sla_reassign_after_minutes' => 60])->save();
        $lead = $this->asTenant($a['tenant'], function () use ($r1) {
            $lead = Lead::create(['full_name' => 'مرة', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $r1->id]);
            $lead->forceFill(['created_at' => now()->subMinutes(70)])->saveQuietly();

            return $lead;
        });
        $sweeper = app(SlaSweeper::class);

        $this->assertSame(1, $sweeper->sweep($a['tenant']->fresh())['reassigned']);
        $this->travel(200)->minutes();
        $this->assertSame(0, $sweeper->sweep($a['tenant']->fresh())['reassigned']);
        $this->assertSame(1, $lead->fresh()->sla_reassign_count);
    }

    /** Rollback and restore: the migration drops only what it added, and running it again restores the columns and the backfill. */
    public function test_the_migration_rolls_back_without_touching_existing_data_and_restores_cleanly(): void
    {
        $a = $this->provisionTenant('Migrate A');
        $rep = $this->makeUser($a['tenant']);
        $this->leads($a, $rep, 3);
        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $a['tenant']->id)->first();
        DB::table('leads')->where('id', $lead->id)->update(['sla_reassigned_at' => now()->subHour()]);
        $before = [DB::table('leads')->count(), DB::table('users')->count(), DB::table('tenant_settings')->count()];

        $migration = require database_path('migrations/2026_12_31_100000_add_presence_and_capacity_rules.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('leads', 'sla_reassign_count'));
        $this->assertFalse(Schema::hasColumn('users', 'team'));
        $this->assertFalse(Schema::hasColumn('tenant_settings', 'team_capacity'));
        $this->assertSame($before, [DB::table('leads')->count(), DB::table('users')->count(), DB::table('tenant_settings')->count()]);
        $this->assertSame(1, DB::table('leads')->whereNotNull('sla_reassigned_at')->count(), 'existing column lost');

        $migration->up();
        $this->assertTrue(Schema::hasColumn('leads', 'sla_reassign_count'));
        $this->assertSame(1, (int) DB::table('leads')->where('id', $lead->id)->value('sla_reassign_count'), 'backfill from the old timestamp');
        $this->assertSame(0, (int) DB::table('leads')->where('id', '!=', $lead->id)->max('sla_reassign_count'));
        $this->assertSame(1, (int) DB::table('tenant_settings')->where('tenant_id', $a['tenant']->id)->value('sla_reassign_max'));
        $this->assertSame($before, [DB::table('leads')->count(), DB::table('users')->count(), DB::table('tenant_settings')->count()]);
    }

    public function test_the_settings_and_a_persons_team_are_saved_by_their_own_workspace_only(): void
    {
        $a = $this->provisionTenant('Save A');
        $b = $this->provisionTenant('Save B');
        $rep = $this->makeUser($a['tenant']);

        $this->actingAs($a['admin'])->patchJson('/api/v1/settings', [
            'presence_idle_minutes' => 20, 'sla_reassign_max' => 2, 'urgent_load_weight' => 2, 'team_capacity' => ['الشمال' => 30],
        ])->assertOk();
        $this->actingAs($a['admin'])->patchJson('/api/v1/users/'.$rep->uuid, ['team' => 'الشمال'])->assertOk();

        $shown = $this->actingAs($a['admin'])->getJson('/api/v1/settings')->assertOk()->json('data.settings');
        $this->assertSame([20, 2, 2, 30], [$shown['presence_idle_minutes'], $shown['sla_reassign_max'], $shown['urgent_load_weight'], $shown['team_capacity']['الشمال']]);
        $this->assertSame('الشمال', $rep->fresh()->team);

        $other = $this->actingAs($b['admin'])->getJson('/api/v1/settings')->assertOk()->json('data.settings');
        $this->assertNull($other['presence_idle_minutes']);
        $this->assertSame(1, $other['sla_reassign_max']);
        $this->actingAs($b['admin'])->patchJson('/api/v1/users/'.$rep->uuid, ['team' => 'x'])->assertNotFound();

        $this->actingAs($a['admin'])->patchJson('/api/v1/settings', ['sla_reassign_max' => 9])->assertUnprocessable();
    }
}
