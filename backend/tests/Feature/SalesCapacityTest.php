<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesCapacityTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function lead(array $t, ?int $owner, array $set = []): Lead
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (53000000 + $this->n), 8, '0', STR_PAD_LEFT), 'assigned_to' => $owner]));
        if ($set) {
            DB::table('leads')->where('id', $lead->id)->update($set);
        }

        return $lead;
    }

    private function rep(array $t): User
    {
        return $this->asTenant($t['tenant'], fn () => User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => 'sales', 'is_active' => true]));
    }

    public function test_the_manager_sees_each_persons_load_and_a_figure_equals_the_list_it_counts(): void
    {
        $t = $this->provisionTenant('Cap Co');
        $r1 = $this->rep($t);
        $r2 = $this->rep($t);
        $stuck = ['status' => 'contacted', 'first_contact_at' => now()->subDays(25), 'last_contact_at' => now()->subDays(10)];
        $this->lead($t, $r1->id, $stuck);
        $this->lead($t, $r1->id);
        $this->lead($t, $r1->id);
        $this->lead($t, $r2->id);
        $this->lead($t, null, ['assigned_to' => null]);
        $this->lead($t, $r2->id, ['status' => 'lost', 'lost_at' => now(), 'first_contact_at' => now()->subDay()]);

        $d = $this->actingAs($t['admin'])->getJson('/api/v1/sales/capacity')->assertOk()->json('data');
        $row = collect($d['people'])->firstWhere('user.id', $r1->uuid);
        $other = collect($d['people'])->firstWhere('user.id', $r2->uuid);

        $this->assertSame(3, $row['open']);
        $this->assertSame(1, $row['stalled']);
        $this->assertSame(1, $other['open']);
        $this->assertSame(1, $d['unassigned']);
        $this->assertEquals(75.0, $row['share']);

        // The stalled figure is the length of the list it opens, for that person.
        $list = $this->actingAs($t['admin'])->getJson('/api/v1/leads?stalled=1&assigned_to='.$r1->uuid.'&per_page=50')->assertOk();
        $this->assertCount($row['stalled'], $list->json('data'));
    }

    public function test_a_rep_is_refused_and_another_workspace_never_appears(): void
    {
        $a = $this->provisionTenant('Cap A');
        $b = $this->provisionTenant('Cap B');
        $rep = $this->rep($a);
        $this->lead($a, $rep->id);
        $repB = $this->rep($b);
        $this->lead($b, $repB->id);

        $this->actingAs($rep)->getJson('/api/v1/sales/capacity')->assertForbidden();

        $d = $this->actingAs($a['admin'])->getJson('/api/v1/sales/capacity')->assertOk()->json('data.people');
        $this->assertNull(collect($d)->firstWhere('user.id', $repB->uuid));
        $this->assertSame(1, collect($d)->firstWhere('user.id', $rep->uuid)['open']);
    }
}
