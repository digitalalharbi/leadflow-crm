<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The central queue beyond the original five lists (lane F, spec §7.ب): lateness as a chip, customers ready to act
 * on, leads nobody owns, filters by project / owner / priority, and a snooze that says why.
 */
class MyDayQueueTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-25 07:00:00');
        $this->t = $this->provisionTenant('Queue Co');
        $this->withoutJourney($this->t['tenant']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(array $attributes = [], array $columns = [], $tenant = null, ?int $owner = null): Lead
    {
        $tenant ??= $this->t['tenant'];
        $owner = array_key_exists('owner', $attributes) ? $attributes['owner'] : ($owner ?? $this->t['admin']->id);
        unset($attributes['owner']);

        return $this->asTenant($tenant, function () use ($attributes, $columns, $owner) {
            $lead = Lead::create($attributes + [
                'full_name' => 'عميل '.random_int(100, 999), 'phone_normalized' => '+9665004'.self::uniqueDigits(5),
                'status' => 'new', 'assigned_to' => $owner,
            ]);

            if ($columns !== []) {
                Lead::withoutGlobalScopes()->whereKey($lead->id)->update($columns);
            }

            return $lead->fresh();
        });
    }

    private function day(array $query = [], $as = null): array
    {
        return $this->actingAs($as ?? $this->t['admin'])->getJson('/api/v1/my-day?'.http_build_query($query))->assertOk()->json('data');
    }

    public function test_a_late_first_contact_is_tagged_sla_breached_but_stays_a_first_contact(): void
    {
        $late = $this->lead([], ['created_at' => now()->subHours(3)]);
        $fresh = $this->lead([], ['created_at' => now()->subMinutes(5)]);

        $data = $this->day();
        $items = collect($data['items'])->keyBy('id');

        $this->assertSame('first_contact', $items[$late->uuid]['kind']);
        $this->assertContains('sla_breached', $items[$late->uuid]['kinds']);
        $this->assertNotContains('sla_breached', $items[$fresh->uuid]['kinds']);
        $this->assertSame(1, $data['counts']['sla_breached']);
        $this->assertSame(2, $data['counts']['first_contact']);
    }

    public function test_a_customer_who_is_ready_to_act_is_its_own_list(): void
    {
        $ready = $this->lead(['status' => 'contacted'], ['first_contact_at' => now()->subDay(), 'interest_level' => 'visit_ready']);
        $this->lead(['status' => 'contacted'], ['first_contact_at' => now()->subDay(), 'interest_level' => 'cold']);

        $data = $this->day();

        $this->assertSame(1, $data['counts']['ready']);
        $this->assertSame('ready', collect($data['items'])->firstWhere('id', $ready->uuid)['kind']);
        // The same SQL as the Leads list's named view.
        $rows = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?view=ready&per_page=50')->assertOk()->json('data');
        $this->assertCount(1, $rows);
    }

    public function test_unassigned_leads_are_listed_with_their_reason_and_can_be_claimed_by_those_who_work_leads(): void
    {
        $lead = $this->lead(['owner' => null], ['unassigned_reason' => 'at_capacity']);
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));

        $mine = $this->day([], $rep);
        $item = collect($mine['items'])->firstWhere('id', $lead->uuid);

        $this->assertSame('unassigned', $item['kind']);
        $this->assertSame('at_capacity', $item['unassigned_reason']);
        $this->assertTrue($item['can_claim']);
        $this->assertSame(1, $mine['counts']['unassigned']);
    }

    public function test_a_person_outside_a_project_does_not_see_its_unassigned_leads(): void
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'المنار']));
        $this->lead(['owner' => null, 'project_id' => $project->id]);
        $outsider = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Manager, ['all_projects' => false]));

        $this->assertSame(0, $this->day([], $outsider)['counts']['unassigned']);
        $this->assertSame(1, $this->day()['counts']['unassigned']);
    }

    public function test_filters_narrow_every_list_by_project_and_priority(): void
    {
        $a = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'أ']));
        $b = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'ب']));
        $inA = $this->lead(['project_id' => $a->id], ['created_at' => now()->subMinutes(5)]);
        $inB = $this->lead(['project_id' => $b->id], ['created_at' => now()->subMinutes(5), 'is_priority' => true]);

        $this->assertCount(2, $this->day()['items']);

        $onlyA = $this->day(['project' => $a->uuid]);
        $this->assertSame([$inA->uuid], collect($onlyA['items'])->pluck('id')->all());
        $this->assertSame('أ', $onlyA['items'][0]['project']['name']);

        $priority = $this->day(['priority' => 1]);
        $this->assertSame([$inB->uuid], collect($priority['items'])->pluck('id')->all());
        $this->assertTrue($priority['items'][0]['priority']);

        // A project that is not this workspace's is an empty day, never the whole one.
        $other = $this->provisionTenant('Other Queue Co');
        $foreign = $this->asTenant($other['tenant'], fn () => Project::create(['name' => 'غريب']));
        $this->assertSame([], $this->day(['project' => $foreign->uuid])['items']);
    }

    public function test_a_manager_can_read_a_colleagues_day_and_a_rep_cannot(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $other = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $theirs = $this->lead(['owner' => $rep->id], ['created_at' => now()->subMinutes(5)]);
        $this->lead([], ['created_at' => now()->subMinutes(5)]);

        $asManager = $this->day(['owner' => $rep->uuid]);
        $this->assertSame([$theirs->uuid], collect($asManager['items'])->pluck('id')->all());
        $this->assertSame($rep->uuid, $asManager['filters']['owner']);

        // A rep asking for a colleague's day gets their own, not the colleague's.
        $asRep = $this->day(['owner' => $other->uuid], $rep);
        $this->assertSame([$theirs->uuid], collect($asRep['items'])->pluck('id')->all());

        // Somebody who is not in this workspace is an empty day.
        $stranger = $this->provisionTenant('Stranger Co');
        $this->assertSame([], $this->day(['owner' => $stranger['admin']->uuid])['items']);
    }

    public function test_another_workspaces_unassigned_leads_never_reach_the_queue(): void
    {
        $other = $this->provisionTenant('Other Unassigned Co');
        $this->withoutJourney($other['tenant']);
        $this->lead(['owner' => null], [], $other['tenant']);

        $this->assertSame(0, $this->day()['counts']['unassigned']);
    }

    public function test_snoozing_with_a_reason_moves_the_reminder_and_writes_why(): void
    {
        $lead = $this->lead(['status' => 'contacted'], ['first_contact_at' => now()->subDays(2)]);
        $due = now()->subHours(2);
        $followUp = $this->asTenant($this->t['tenant'], fn () => FollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $this->t['admin']->id, 'created_by' => $this->t['admin']->id, 'due_at' => $due, 'status' => FollowUp::PENDING]));
        $until = now()->addDay()->toIso8601String();

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/follow-ups/{$followUp->uuid}", ['due_at' => $until, 'reason' => 'waiting_docs'])->assertOk();

        $this->assertTrue($followUp->fresh()->due_at->isFuture());
        $note = $this->asTenant($this->t['tenant'], fn () => LeadActivity::where('lead_id', $lead->id)->where('type', 'note_added')->latest('id')->first());
        $this->assertTrue($note->meta['snooze']);
        $this->assertSame('waiting_docs', $note->meta['reason']);

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/follow-ups/{$followUp->uuid}", ['due_at' => $until, 'reason' => 'nonsense'])->assertUnprocessable();
    }
}
