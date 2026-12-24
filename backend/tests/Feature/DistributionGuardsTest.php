<?php

namespace Tests\Feature;

use App\Domain\Sla\SlaSweeper;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\SlaBreachNotification;
use App\Services\Leads\LeadAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Distribution that respects who can take a lead (lane F, spec §7.أ).
 *
 * Protects: a person who cannot see a lead's project is never given its lead, however idle; a person at their own
 * ceiling is skipped and, when everyone is full, the lead waits in the unassigned queue WITH the reason; working
 * hours steer a lead to whoever is on shift without ever stranding it; two workers can never hand one lead to two
 * people; the managers are told once about a lead nobody owns; and none of it crosses workspaces.
 */
class DistributionGuardsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private int $phones = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-25 07:00:00'); // 10:00 in Riyadh, a Friday
        $this->t = $this->provisionTenant('Guard Co');
        $this->withoutJourney($this->t['tenant']);
        $this->t['tenant']->settings->forceFill([
            'assignment_mode' => 'round_robin', 'assignment_strategy' => 'workload', 'timezone' => 'Asia/Riyadh',
            'first_contact_target_minutes' => 30,
        ])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rep(array $attributes = [], Role $role = Role::Sales): User
    {
        return tap($this->makeUser($this->t['tenant'], $role), fn (User $u) => $u->forceFill($attributes)->save())->fresh();
    }

    private function lead(array $attributes = [], $tenant = null): Lead
    {
        $phone = '+96650030'.(1000 + ++$this->phones);

        return $this->asTenant($tenant ?? $this->t['tenant'], fn () => Lead::create($attributes + ['full_name' => 'عميل', 'phone_normalized' => $phone, 'status' => 'new']));
    }

    private function distribute(Lead $lead, $tenant = null): ?User
    {
        $tenant ??= $this->t['tenant'];

        return $this->asTenant($tenant, fn () => app(LeadAssignmentService::class)->distribute($tenant->fresh('settings'), $lead));
    }

    public function test_a_person_who_cannot_see_the_project_never_gets_its_lead(): void
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));
        // A manager limited to chosen projects who has been given none: idle, active, and out of bounds.
        $outsider = $this->rep(['all_projects' => false], Role::Manager);
        $member = $this->rep(['all_projects' => false], Role::Manager);
        $this->asTenant($this->t['tenant'], fn () => $member->projects()->attach($project->id));

        foreach (range(1, 4) as $i) {
            $this->assertSame($member->id, $this->distribute($this->lead(['project_id' => $project->id]))->id);
        }

        $this->assertSame(0, $this->asTenant($this->t['tenant'], fn () => Lead::where('assigned_to', $outsider->id)->count()));
    }

    public function test_nobody_on_the_project_leaves_the_lead_in_the_queue_with_the_reason(): void
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'الياسمين']));
        $this->rep(['all_projects' => false], Role::Manager);

        $lead = $this->lead(['project_id' => $project->id]);

        $this->assertNull($this->distribute($lead));
        $this->assertSame('no_project_member', $lead->fresh()->unassigned_reason);
        $this->assertNull($lead->fresh()->assigned_to);
    }

    public function test_a_person_at_their_ceiling_is_skipped_and_all_full_waits_with_the_reason(): void
    {
        $small = $this->rep(['max_open_leads' => 1]);
        $big = $this->rep();

        $this->assertSame($small->id, $this->distribute($this->lead())->id); // the freest takes the first
        $second = $this->distribute($this->lead());
        $this->assertSame($big->id, $second->id);                            // the full one is skipped, not overfilled

        $big->forceFill(['max_open_leads' => 1])->save();
        $stuck = $this->lead();

        $this->assertNull($this->distribute($stuck));
        $this->assertSame('at_capacity', $stuck->fresh()->unassigned_reason);
        $this->assertSame(1, $this->asTenant($this->t['tenant'], fn () => Lead::where('assigned_to', $small->id)->count()));
    }

    public function test_closed_leads_do_not_fill_a_ceiling(): void
    {
        $rep = $this->rep(['max_open_leads' => 1]);
        $done = $this->lead(['assigned_to' => $rep->id]);
        $this->asTenant($this->t['tenant'], fn () => Lead::withoutGlobalScopes()->whereKey($done->id)->update(['status' => 'won', 'first_contact_at' => now()]));

        $this->assertSame($rep->id, $this->distribute($this->lead())->id);
    }

    public function test_working_hours_steer_to_whoever_is_on_shift_and_never_strand_a_lead(): void
    {
        // 10:00 Riyadh on a Friday (ISO day 5).
        $off = $this->rep(['work_days' => [1, 2, 3], 'work_starts_at' => '09:00', 'work_ends_at' => '17:00']);
        $on = $this->rep(['work_days' => [5], 'work_starts_at' => '09:00', 'work_ends_at' => '17:00']);

        foreach (range(1, 3) as $i) {
            $this->assertSame($on->id, $this->distribute($this->lead())->id);
        }

        $on->forceFill(['work_starts_at' => '18:00', 'work_ends_at' => '22:00'])->save();

        // Nobody is on shift: the lead still has an owner who will see it when they start.
        $this->assertNotNull($this->distribute($this->lead()));
        $this->assertNotNull($off->fresh());
    }

    public function test_a_lead_that_already_has_an_owner_is_never_taken_from_them(): void
    {
        $first = $this->rep();
        $second = $this->rep();
        $lead = $this->lead();
        $service = fn () => app(LeadAssignmentService::class);

        $this->assertTrue($this->asTenant($this->t['tenant'], fn () => $service()->claim($lead, $first)));
        // The second worker held the same stale lead: it loses, and the owner is unchanged.
        $stale = Lead::withoutGlobalScopes()->find($lead->id)->setAttribute('assigned_to', null);
        $this->assertFalse($this->asTenant($this->t['tenant'], fn () => $service()->claim($stale, $second)));
        $this->assertSame($first->id, $lead->fresh()->assigned_to);

        // And distributing a lead somebody took meanwhile leaves it with them.
        $this->assertNull($this->distribute($stale));
        $this->assertSame($first->id, $lead->fresh()->assigned_to);
    }

    public function test_a_manager_cannot_hand_a_lead_to_somebody_who_cannot_see_its_project(): void
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'الواحة']));
        $outsider = $this->rep(['all_projects' => false], Role::Manager);
        $lead = $this->lead(['project_id' => $project->id]);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/assign", ['assigned_to' => $outsider->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->assertNull($lead->fresh()->assigned_to);

        $this->asTenant($this->t['tenant'], fn () => $outsider->projects()->attach($project->id));
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/assign", ['assigned_to' => $outsider->uuid])->assertOk();
    }

    public function test_press_distribute_places_what_it_can_and_says_what_it_could_not(): void
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'القمة']));
        $rep = $this->rep();
        $this->rep(['all_projects' => false], Role::Manager);
        $open = $this->lead();
        $this->lead(['project_id' => $project->id]);

        $res = $this->actingAs($this->t['admin'])->postJson('/api/v1/leads/unassigned/distribute')->assertOk()->json('data');

        // Both go to the rep who can take them; nobody is left over because the rep sees every project.
        $this->assertSame(2, $res['assigned']);
        $this->assertSame($rep->id, $open->fresh()->assigned_to);

        // A rep cannot press it.
        $this->actingAs($rep)->postJson('/api/v1/leads/unassigned/distribute')->assertForbidden();
    }

    public function test_taking_a_lead_needs_the_project_and_is_once(): void
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'الريان']));
        $outsider = $this->rep(['all_projects' => false], Role::Manager);
        $rep = $this->rep();
        $lead = $this->lead(['project_id' => $project->id]);

        // The lead is not even visible to somebody outside its project: not found, not "forbidden".
        $this->actingAs($outsider)->postJson("/api/v1/leads/{$lead->uuid}/claim")->assertNotFound();

        $this->actingAs($rep)->postJson("/api/v1/leads/{$lead->uuid}/claim")->assertOk();
        $this->assertSame($rep->id, $lead->fresh()->assigned_to);

        $other = $this->rep();
        $this->actingAs($other)->postJson("/api/v1/leads/{$lead->uuid}/claim")->assertUnprocessable();
        $this->assertSame($rep->id, $lead->fresh()->assigned_to);
    }

    public function test_the_managers_hear_once_about_a_lead_nobody_owns(): void
    {
        $lead = $this->lead();
        Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['created_at' => now()->subMinutes(90)]);
        $sweeper = fn () => $this->asTenant($this->t['tenant'], fn () => app(SlaSweeper::class)->escalateUnassigned($this->t['tenant']->fresh('settings')));

        $this->assertSame(1, $sweeper());
        $this->assertSame(0, $sweeper(), 'Escalated twice.');
        $this->assertNotNull($lead->fresh()->unassigned_escalated_at);

        $heard = $this->t['admin']->notifications()->where('type', 'sla')->get()->filter(fn ($n) => ($n->data['stage'] ?? null) === SlaBreachNotification::UNASSIGNED);
        $this->assertCount(1, $heard);

        // A fresh lead is within its target and is left alone.
        $this->lead();
        $this->assertSame(0, $sweeper());
    }

    public function test_another_workspace_is_never_touched_and_never_leaks(): void
    {
        $other = $this->provisionTenant('Other Guard Co');
        $this->withoutJourney($other['tenant']);
        $other['tenant']->settings->forceFill(['assignment_mode' => 'round_robin'])->save();
        $theirRep = $this->makeUser($other['tenant']);
        $theirs = $this->lead([], $other['tenant']);
        $mine = $this->lead();
        $this->rep();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/leads/unassigned/distribute')->assertOk();

        $this->assertNull(Lead::withoutGlobalScopes()->find($theirs->id)->assigned_to);
        $this->assertNotNull($mine->fresh()->assigned_to);
        $this->assertNotSame($theirRep->id, $mine->fresh()->assigned_to);

        // A foreign uuid is not found, whatever the person is allowed to do in their own workspace.
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$theirs->uuid}/claim")->assertNotFound();
    }

    public function test_a_manual_workspace_records_that_it_is_waiting_for_a_hand(): void
    {
        $this->t['tenant']->settings->forceFill(['assignment_mode' => 'manual'])->save();

        $lead = $this->lead();
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            $service = app(LeadAssignmentService::class);
            $this->assertNull($service->pickAssignee($this->t['tenant']->fresh('settings'), $lead));
            $service->noteUnassigned($lead);
        });

        $this->assertSame('manual', $lead->fresh()->unassigned_reason);
    }
}
