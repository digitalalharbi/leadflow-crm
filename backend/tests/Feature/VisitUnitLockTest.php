<?php

namespace Tests\Feature;

use App\Domain\Visits\VisitWorkflow;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two reps booking the same unit at the same moment: the booking locks make the second one wait for the first, so it
 * reads the first one's row and is refused, instead of both passing the collision check and both inserting.
 */
class VisitUnitLockTest extends TestCase
{
    use RefreshDatabase;

    private function otherConnection(): Connection
    {
        Config::set('database.connections.visit_lock_probe', Config::get('database.connections.'.Config::get('database.default')));
        DB::purge('visit_lock_probe');

        return DB::connection('visit_lock_probe');
    }

    private function tryLock(Connection $other, int $namespace, int $key): bool
    {
        return (bool) $other->selectOne('select pg_try_advisory_xact_lock(?, ?) as got', [$namespace, $key])->got;
    }

    public function test_a_second_booking_cannot_take_the_unit_while_the_first_is_still_deciding(): void
    {
        DB::beginTransaction();
        VisitWorkflow::lockFor(4242, 7);

        $other = $this->otherConnection();
        $other->beginTransaction();
        // The second booking, on its own connection, is told to wait: the unit is taken, and so is the person.
        $this->assertFalse($this->tryLock($other, VisitWorkflow::LOCK_UNIT, 4242));
        $this->assertFalse($this->tryLock($other, VisitWorkflow::LOCK_REP, 7));
        // Another unit and another person are not held up by it.
        $this->assertTrue($this->tryLock($other, VisitWorkflow::LOCK_UNIT, 4243));
        $this->assertTrue($this->tryLock($other, VisitWorkflow::LOCK_REP, 8));
        $other->rollBack();

        DB::rollBack();
        $after = $this->otherConnection();
        $after->beginTransaction();
        $this->assertTrue($this->tryLock($after, VisitWorkflow::LOCK_UNIT, 4242), 'the lock goes with the transaction');
        $after->rollBack();
    }

    public function test_the_booking_that_waited_sees_the_first_booking_and_is_refused_and_the_other_workspace_is_untouched(): void
    {
        $a = $this->provisionTenant('Estate A');
        $b = $this->provisionTenant('Estate B');
        $mk = function (array $t) {
            $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'النرجس', 'sales_template' => 'real_estate']));
            $unit = $this->asTenant($t['tenant'], fn () => Property::create(['project_id' => $project->id, 'code' => 'A-1', 'property_type' => 'apartment', 'price_minor' => 90_000_000]));
            $lead = fn (?int $owner = null) => $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'project_id' => $project->id, 'status' => 'contacted', 'assigned_to' => $owner ?? $t['admin']->id]));

            return [$unit, $lead];
        };
        [$unitA, $leadA] = $mk($a);
        [$unitB, $leadB] = $mk($b);
        $at = now()->addDays(2)->startOfHour()->toIso8601String();

        $this->actingAs($a['admin'])->postJson('/api/v1/appointments', ['lead_id' => $leadA()->uuid, 'scheduled_at' => $at, 'property_id' => $unitA->uuid])->assertCreated();
        // A colleague's lead, the same unit, the same hour: the unit is the only thing they collide on.
        $colleague = $this->asTenant($a['tenant'], fn () => $this->makeUser($a['tenant'], Role::Sales));
        $this->actingAs($a['admin'])->postJson('/api/v1/appointments', ['lead_id' => $leadA($colleague->id)->uuid, 'scheduled_at' => $at, 'property_id' => $unitA->uuid])
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.kind', 'unit');
        // The same person in the same hour on another unit collides on the person.
        $this->actingAs($a['admin'])->postJson('/api/v1/appointments', ['lead_id' => $leadA()->uuid, 'scheduled_at' => $at])
            ->assertStatus(409)->assertJsonPath('errors.conflicts.0.kind', 'rep');

        // The same hour on the other workspace's own unit is nobody else's business.
        $this->actingAs($b['admin'])->postJson('/api/v1/appointments', ['lead_id' => $leadB()->uuid, 'scheduled_at' => $at, 'property_id' => $unitB->uuid])->assertCreated();
        // And a unit of A is not found by B at all: it resolves to no unit, so B's visit neither collides with A's nor holds it.
        $this->actingAs($b['admin'])->postJson('/api/v1/appointments', ['lead_id' => $leadB()->uuid, 'scheduled_at' => now()->addDays(5)->startOfHour()->toIso8601String(), 'property_id' => $unitA->uuid])->assertCreated();
        $this->assertSame(0, $this->asTenant($a['tenant'], fn () => Appointment::where('property_id', $unitA->id)->where('scheduled_at', '>', now()->addDays(4))->count()));
    }
}
