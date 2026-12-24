<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\NotifyExpiringReservations;
use App\Models\DealEntry;
use App\Models\DealStep;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ImportantNotification;
use App\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A hold is a promise with a clock (lane journey, spec §5): a warning before it lapses, extend and release for the
 * people allowed to, one open hold per unit even against the application's own mistakes, and no revenue until the
 * hold is confirmed.
 *
 * Tenant isolation: another workspace's reservation is a 404 on extend and release, and its expiry never warns this
 * workspace's people (`test_another_workspace_neither_acts_on_nor_hears_of_this_hold`).
 */
class ReservationHoldSafetyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 08:00:00');
        Notification::fake();
        $this->t = $this->provisionTenant('Holds Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));
        $this->rep = $this->makeUser($this->t['tenant'], Role::Sales);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function unit(string $code): Property
    {
        return $this->asTenant($this->t['tenant'], fn () => Property::create(['project_id' => $this->project->id, 'code' => $code, 'property_type' => 'apartment', 'price_minor' => 90_000_000]));
    }

    private function lead(?User $owner = null, $tenant = null): Lead
    {
        $tenant ??= $this->t['tenant'];

        return $this->asTenant($tenant, fn () => Lead::create([
            'full_name' => 'عميل', 'phone_normalized' => '+9665514'.self::uniqueDigits(5), 'project_id' => $tenant->id === $this->t['tenant']->id ? $this->project->id : null,
            'status' => 'contacted', 'assigned_to' => ($owner ?? $this->rep)->id,
        ]));
    }

    private function hold(Lead $lead, Property $unit, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $lead->uuid, 'property_id' => $unit->uuid])->assertCreated()->json('data.reservation');
    }

    /** What the hourly job does, run for every workspace without depending on the queue driver of the machine. */
    private function sweepWarnings(): void
    {
        foreach ([$this->t['tenant']->id, ...Tenant::query()->where('id', '!=', $this->t['tenant']->id)->pluck('id')->all()] as $id) {
            (new NotifyExpiringReservations($id))->handle(app(TenantContext::class));
        }
    }

    private function warnings(User $user): int
    {
        return Notification::sent($user, ImportantNotification::class)->where('kind', 'reservation_expiring_soon')->count();
    }

    // ------------------------------------------------------------------ the warning

    public function test_a_hold_about_to_lapse_warns_its_owner_and_the_managers_once_per_expiry(): void
    {
        $unit = $this->unit('A-1');
        $reservation = $this->hold($this->lead(), $unit);

        // 20 hours left: too early for the last-hours warning (the day-before reminder is a separate, older alert).
        Reservation::query()->where('uuid', $reservation['id'])->update(['expires_at' => now()->addHours(20)]);
        $this->sweepWarnings();
        $this->assertSame(0, $this->warnings($this->rep));

        Reservation::query()->where('uuid', $reservation['id'])->update(['expires_at' => now()->addHours(5)]);
        $this->sweepWarnings();
        $this->sweepWarnings();

        $this->assertSame(1, $this->warnings($this->rep), 'the owner is told once however often the sweep runs');
        $this->assertSame(1, $this->warnings($this->t['admin']), 'and so is a manager');
        $this->assertSame('critical', Notification::sent($this->rep, ImportantNotification::class)->first()->severity);

        // Extending moves the end: the new end, once it nears, is a new fact worth a new warning.
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 1])->assertOk();
        Carbon::setTestNow(now()->addHours(24));
        $this->sweepWarnings();
        $this->assertSame(2, $this->warnings($this->rep));
    }

    public function test_a_confirmed_or_ended_hold_is_never_warned_about(): void
    {
        $confirmed = $this->hold($this->lead(), $this->unit('B-1'));
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$confirmed['id']}/confirm")->assertOk();
        $released = $this->hold($this->lead(), $this->unit('B-2'));
        Reservation::query()->where('uuid', $released['id'])->update(['expires_at' => now()->addHours(3)]);
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$released['id']}/release", ['reason' => 'غيّر رأيه'])->assertOk();

        $this->sweepWarnings();

        $this->assertSame(0, $this->warnings($this->rep));
    }

    public function test_the_hourly_command_queues_one_job_only_for_a_workspace_with_a_hold_ending_soon(): void
    {
        Queue::fake();
        $other = $this->provisionTenant('Quiet Co');
        $reservation = $this->hold($this->lead(), $this->unit('H-1'));
        Reservation::query()->where('uuid', $reservation['id'])->update(['expires_at' => now()->addHours(4)]);

        Artisan::call('leadflow:warn-expiring-reservations');

        Queue::assertPushed(NotifyExpiringReservations::class, 1);
        Queue::assertPushed(NotifyExpiringReservations::class, fn ($job) => $job->tenantId === $this->t['tenant']->id && $job->tenantId !== $other['tenant']->id);
    }

    public function test_the_warning_job_leaves_a_trace_when_it_fails_for_good(): void
    {
        (new NotifyExpiringReservations($this->t['tenant']->id))->failed(new \RuntimeException('boom'));

        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->t['tenant']->id, 'action' => 'job.failed']);
    }

    // ------------------------------------------------------------------ extend and release

    public function test_extend_and_release_belong_to_people_who_may_edit_reservations_and_obey_the_rules(): void
    {
        $reservation = $this->hold($this->lead(), $this->unit('C-1'));
        $viewer = $this->makeUser($this->t['tenant'], Role::ClientViewer);
        $first = Reservation::query()->where('uuid', $reservation['id'])->value('expires_at');

        $this->actingAs($viewer)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 2])->assertForbidden();
        $this->actingAs($viewer)->postJson("/api/v1/reservations/{$reservation['id']}/release", ['reason' => 'x'])->assertForbidden();

        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 2])->assertOk()->assertJsonPath('data.reservation.status', 'pending');
        $this->assertTrue(Reservation::query()->where('uuid', $reservation['id'])->first()->expires_at->gt($first));

        // A few times, never forever.
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 1])->assertOk();
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 1])->assertOk();
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 1])->assertStatus(422)->assertJsonValidationErrors('days');
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 99])->assertStatus(422);

        // Releasing says why, and the unit goes back on the market.
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/release")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/release", ['reason' => 'ما دفع العربون'])->assertOk()->assertJsonPath('data.reservation.status', 'cancelled');
        $this->assertSame('available', Property::query()->where('code', 'C-1')->value('status'));
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 1])->assertStatus(422);
    }

    public function test_the_deal_panel_actions_ask_for_the_same_permission(): void
    {
        $lead = $this->lead();
        $viewer = $this->makeUser($this->t['tenant'], Role::ClientViewer);
        $this->actingAs($this->rep)->postJson("/api/v1/leads/{$lead->uuid}/deal-steps", ['kind' => 'booking', 'property_id' => $this->unit('D-1')->uuid])->assertCreated();
        $step = DealStep::query()->where('lead_id', $lead->id)->where('kind', 'booking')->firstOrFail();

        // The viewer cannot even reach the customer's steps with write rights; the point is the permission itself.
        $this->actingAs($viewer)->postJson("/api/v1/leads/{$lead->uuid}/deal-steps/{$step->uuid}/decide", ['decision' => 'extend', 'days' => 2])->assertForbidden();
        $this->actingAs($this->rep)->postJson("/api/v1/leads/{$lead->uuid}/deal-steps/{$step->uuid}/decide", ['decision' => 'extend', 'days' => 2])->assertOk();
    }

    // ------------------------------------------------------------------ one hold per unit

    public function test_a_unit_cannot_be_held_twice_by_the_application_or_by_the_database(): void
    {
        $unit = $this->unit('E-1');
        $first = $this->hold($this->lead(), $unit);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $this->lead()->uuid, 'property_id' => $unit->uuid])->assertStatus(422);

        // Around the application: a second open row for the same unit is refused by the index itself.
        $other = $this->lead();
        try {
            // A savepoint, so the refused insert does not poison the test's own transaction.
            DB::transaction(fn () => $this->asTenant($this->t['tenant'], fn () => Reservation::create(['lead_id' => $other->id, 'property_id' => $unit->id, 'project_id' => $this->project->id, 'status' => 'pending', 'reserved_at' => now(), 'expires_at' => now()->addDay()])));
            $this->fail('the database accepted a second open hold on one unit');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // An ended hold does not block the next one.
        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$first['id']}/release", ['reason' => 'انسحب'])->assertOk();
        $this->hold($other, $unit);
        $this->assertSame(1, Reservation::query()->where('property_id', $unit->id)->whereIn('status', Reservation::OPEN)->count());
    }

    // ------------------------------------------------------------------ no revenue before confirmation

    public function test_a_pending_hold_cannot_be_converted_and_no_revenue_exists_until_it_is_confirmed(): void
    {
        $lead = $this->lead();
        $unit = $this->unit('F-1');
        $reservation = $this->hold($lead, $unit);

        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/convert", ['deal_value' => 900000])->assertStatus(422);
        $this->assertNotSame('won', $lead->fresh()->status->value);
        $this->assertNull($lead->fresh()->deal_value_minor);
        $this->assertSame(0, DealEntry::count());

        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/confirm")->assertOk();
        $this->assertNull($lead->fresh()->deal_value_minor, 'a confirmed hold is still not a sale');

        $this->actingAs($this->rep)->postJson("/api/v1/reservations/{$reservation['id']}/convert", ['deal_value' => 900000])->assertOk();
        $this->assertSame(90_000_000, $lead->fresh()->deal_value_minor);
    }

    // ------------------------------------------------------------------ isolation

    public function test_another_workspace_neither_acts_on_nor_hears_of_this_hold(): void
    {
        $reservation = $this->hold($this->lead(), $this->unit('G-1'));
        Reservation::query()->where('uuid', $reservation['id'])->update(['expires_at' => now()->addHours(2)]);

        $other = $this->provisionTenant('Other Holds Co');
        $this->actingAs($other['admin'])->postJson("/api/v1/reservations/{$reservation['id']}/extend", ['days' => 1])->assertNotFound();
        $this->actingAs($other['admin'])->postJson("/api/v1/reservations/{$reservation['id']}/release", ['reason' => 'x'])->assertNotFound();

        $this->sweepWarnings();
        $this->assertSame(0, $this->warnings($other['admin']));
        $this->assertSame(1, $this->warnings($this->t['admin']));
    }
}
