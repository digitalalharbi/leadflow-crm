<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The decisions a manager owes the team, counted on the server over everything visible: old automated follow-ups
 * (and who carries them), leads owned by people who never signed in, and the qualification state. The two bulk
 * actions need an explicit confirm, touch only what the manager may, and never cross a workspace.
 */
class TeamHealthTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Health Co');
    }

    private function lead(array $t, ?User $owner, string $status = 'contacted'): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($owner, $status) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'assigned_to' => $owner?->id]);
            DB::table('leads')->where('id', $lead->id)->update(['status' => $status, 'first_contact_at' => now()->subDays(80)]);

            return $lead->fresh();
        });
    }

    /** A pending call, late by $days; created by nobody (a rule) unless $by is given. */
    private function lateCall(array $t, Lead $lead, int $days, ?User $by = null): void
    {
        $this->asTenant($t['tenant'], fn () => FollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $lead->assigned_to, 'created_by' => $by?->id, 'due_at' => now()->subDays($days), 'status' => 'pending']));
    }

    private function health($user)
    {
        return $this->actingAs($user)->getJson('/api/v1/my-day/health');
    }

    private function signedIn(User $u): User
    {
        $u->forceFill(['last_login_at' => now()])->save();

        return $u;
    }

    public function test_it_counts_every_late_call_not_a_page_and_names_who_carries_most(): void
    {
        $busy = $this->signedIn($this->makeUser($this->t['tenant'], Role::Sales, ['name' => 'مندوب أ']));
        $calm = $this->signedIn($this->makeUser($this->t['tenant'], Role::Sales, ['name' => 'مندوب ب']));
        foreach (range(1, 130) as $i) {
            $this->lateCall($this->t, $this->lead($this->t, $busy), 60);
        }
        $this->lateCall($this->t, $this->lead($this->t, $calm), 5, $this->t['admin']);

        $res = $this->health($this->t['admin'])->assertOk();

        $this->assertSame(131, $res->json('data.late_follow_ups.total'));
        $this->assertSame(130, $res->json('data.late_follow_ups.automated'));
        $this->assertSame($busy->uuid, $res->json('data.late_follow_ups.worst_rep.id'));
        $this->assertSame(130, $res->json('data.late_follow_ups.worst_rep.late'));
        $this->assertGreaterThanOrEqual(59, $res->json('data.late_follow_ups.oldest_days'));
    }

    public function test_a_rep_cannot_read_or_act(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);

        $this->health($rep)->assertForbidden();
        $this->actingAs($rep)->postJson('/api/v1/my-day/health/close-automated', ['confirm' => true, 'older_than_days' => 30])->assertForbidden();
        $this->actingAs($rep)->postJson('/api/v1/my-day/health/reassign-idle', ['confirm' => true, 'to' => $rep->uuid])->assertForbidden();
    }

    public function test_closing_needs_confirm_closes_only_old_automated_calls_and_leaves_a_persons_alone(): void
    {
        $owner = $this->signedIn($this->makeUser($this->t['tenant'], Role::Sales));
        $old = $this->lead($this->t, $owner);
        $recent = $this->lead($this->t, $owner);
        $mine = $this->lead($this->t, $owner);
        $this->lateCall($this->t, $old, 60);
        $this->lateCall($this->t, $recent, 10);
        $this->lateCall($this->t, $mine, 60, $this->t['admin']);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/close-automated', ['older_than_days' => 30])->assertStatus(422);

        $res = $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/close-automated', ['confirm' => true, 'older_than_days' => 30])->assertOk();

        $this->assertSame(1, $res->json('data.closed'));
        $this->assertSame(0, $res->json('data.remaining'));
        $this->assertSame('cancelled', DB::table('follow_ups')->where('lead_id', $old->id)->value('status'));
        $this->assertSame('pending', DB::table('follow_ups')->where('lead_id', $recent->id)->value('status'));
        $this->assertSame('pending', DB::table('follow_ups')->where('lead_id', $mine->id)->value('status'));
        $this->assertSame(2, $this->health($this->t['admin'])->json('data.late_follow_ups.total') - 0);
    }

    public function test_leads_of_people_who_never_signed_in_are_listed_and_handed_over_with_confirm(): void
    {
        $ghost = $this->makeUser($this->t['tenant'], Role::Sales, ['name' => 'لم يدخل']);
        $active = $this->signedIn($this->makeUser($this->t['tenant'], Role::Sales, ['name' => 'نشط']));
        foreach (range(1, 3) as $i) {
            $this->lead($this->t, $ghost);
        }
        $this->lead($this->t, $ghost, 'lost');
        $this->lead($this->t, $active);

        $idle = $this->health($this->t['admin'])->assertOk()->json('data.idle_reps');
        $this->assertSame(3, $idle['open_leads']);
        $this->assertSame($ghost->uuid, $idle['reps'][0]['id']);
        $this->assertSame([$active->uuid], array_column($idle['candidates'], 'id'));

        $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/reassign-idle', ['to' => $active->uuid])->assertStatus(422);
        // Someone who never signed in cannot be the one handed the leads.
        $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/reassign-idle', ['confirm' => true, 'to' => $ghost->uuid])->assertNotFound();

        $res = $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/reassign-idle', ['confirm' => true, 'to' => $active->uuid])->assertOk();
        $this->assertSame(3, $res->json('data.moved'));
        $this->assertSame(0, $this->health($this->t['admin'])->json('data.idle_reps.open_leads'));
        $this->assertSame(0, DB::table('leads')->where('assigned_to', $ghost->id)->where('status', '!=', 'lost')->count());
    }

    public function test_the_qualification_state_counts_the_open_leads_never_assessed(): void
    {
        $this->lead($this->t, null);
        $this->lead($this->t, null);
        $q = $this->lead($this->t, null);
        DB::table('leads')->where('id', $q->id)->update(['qualification_status' => 'qualified']);

        $res = $this->health($this->t['admin'])->assertOk();

        $this->assertSame(3, $res->json('data.qualification.open'));
        $this->assertSame(2, $res->json('data.qualification.unassessed'));
        $this->assertSame(1, $res->json('data.qualification.qualified'));
        $this->assertTrue($res->json('data.can_change_rules'));
    }

    public function test_another_workspace_is_never_counted_closed_or_handed_over(): void
    {
        $b = $this->provisionTenant('Other Health Co');
        $ghostB = $this->makeUser($b['tenant'], Role::Sales);
        $leadB = $this->lead($b, $ghostB);
        $this->lateCall($b, $leadB, 90);
        $mine = $this->signedIn($this->makeUser($this->t['tenant'], Role::Sales));

        $res = $this->health($this->t['admin'])->assertOk();
        $this->assertSame(0, $res->json('data.late_follow_ups.total'));
        $this->assertSame(0, $res->json('data.idle_reps.open_leads'));
        $this->assertSame(0, $res->json('data.qualification.open'));

        $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/close-automated', ['confirm' => true, 'older_than_days' => 30])->assertOk()->assertJsonPath('data.closed', 0);
        $this->assertSame('pending', DB::table('follow_ups')->where('lead_id', $leadB->id)->value('status'));
        // A colleague of another workspace cannot be named as the receiver, and the other workspace's leads stay put.
        $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/reassign-idle', ['confirm' => true, 'to' => $ghostB->uuid])->assertNotFound();
        $this->assertSame($ghostB->id, DB::table('leads')->where('id', $leadB->id)->value('assigned_to'));
        $this->assertSame(0, $this->actingAs($this->t['admin'])->postJson('/api/v1/my-day/health/reassign-idle', ['confirm' => true, 'to' => $mine->uuid])->assertOk()->json('data.moved'));
    }
}
