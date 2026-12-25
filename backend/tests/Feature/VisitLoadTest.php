<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The visits each person holds in a window, counted on the server over everything the viewer may see: a busy week is
 * not cut at the page size, a rep sees only their own, a cancelled visit is nobody's load, another workspace never counts.
 */
class VisitLoadTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Load Co');
    }

    private function visits(array $tenant, int $count, ?int $assignee, string $status = 'confirmed', string $at = '2031-03-10 10:00:00'): void
    {
        $this->asTenant($tenant['tenant'], function () use ($count, $assignee, $status, $at) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone' => '0500'.str_pad((string) random_int(0, 999999), 6, '0'), 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);
                Appointment::create(['lead_id' => $lead->id, 'assigned_to' => $assignee, 'scheduled_at' => $at, 'status' => $status]);
            }
        });
    }

    private function load($user, string $from = '2031-03-09', string $to = '2031-03-15')
    {
        return $this->actingAs($user)->getJson("/api/v1/appointments/load?from={$from}&to={$to}");
    }

    public function test_a_busy_week_is_counted_past_the_page_size(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->visits($this->t, 130, $rep->id);
        $this->visits($this->t, 2, null);

        $res = $this->load($this->t['admin'])->assertOk();

        $this->assertSame(130, $res->json('data.people.0.visits'));
        $this->assertSame($rep->uuid, $res->json('data.people.0.id'));
        $this->assertSame(2, $res->json('data.unassigned'));
        $this->assertSame(132, $res->json('data.total'));
    }

    public function test_cancelled_and_out_of_window_visits_are_nobodys_load(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->visits($this->t, 3, $rep->id);
        $this->visits($this->t, 2, $rep->id, 'cancelled');
        $this->visits($this->t, 4, $rep->id, 'confirmed', '2031-05-01 10:00:00');

        $this->assertSame(3, $this->load($this->t['admin'])->assertOk()->json('data.total'));
    }

    public function test_a_rep_sees_only_their_own_load(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $other = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->visits($this->t, 2, $rep->id);
        $this->visits($this->t, 5, $other->id);

        $res = $this->load($rep)->assertOk();

        $this->assertSame(2, $res->json('data.total'));
        $this->assertCount(1, $res->json('data.people'));
        $this->assertStringNotContainsString($other->uuid, json_encode($res->json()));
    }

    public function test_another_workspace_never_counts(): void
    {
        $b = $this->provisionTenant('Other Load Co');
        $this->visits($b, 7, null);
        $this->visits($this->t, 1, null);

        $this->assertSame(1, $this->load($this->t['admin'])->assertOk()->json('data.total'));
    }

    public function test_an_empty_window_and_a_window_too_wide_are_answered(): void
    {
        $this->load($this->t['admin'])->assertOk()->assertJsonPath('data.people', [])->assertJsonPath('data.total', 0);
        $this->load($this->t['admin'], '2031-01-01', '2031-06-01')->assertStatus(422);
    }
}
