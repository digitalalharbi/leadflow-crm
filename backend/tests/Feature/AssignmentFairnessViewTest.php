<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The fairness view: what each person received over 30 days against what their weight says, and each number opens its list. */
class AssignmentFairnessViewTest extends TestCase
{
    use RefreshDatabase;

    private function hand(array $t, User $user, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($user, $count) {
            for ($i = 0; $i < $count; $i++) {
                Lead::create(['full_name' => 'عميل '.$i, 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $user->id]);
            }
        });
    }

    public function test_received_against_weight_is_counted_per_person_and_opens_the_same_list(): void
    {
        $a = $this->provisionTenant('Fair A');
        $b = $this->provisionTenant('Fair B');
        $one = $this->makeUser($a['tenant']);
        $two = $this->makeUser($a['tenant']);
        DB::table('users')->where('id', $two->id)->update(['assignment_weight' => 3]);
        $this->hand($a, $one, 5);
        $this->hand($a, $two, 15);
        $outsider = $this->makeUser($b['tenant']);
        $this->hand($b, $outsider, 40);
        // An old hand-out and an imported archive are not this period's work.
        $old = Lead::withoutGlobalScopes()->where('assigned_to', $one->id)->first();
        DB::table('leads')->where('id', $old->id)->update(['assigned_at' => now()->subDays(60)]);
        $imp = Lead::withoutGlobalScopes()->where('assigned_to', $one->id)->orderByDesc('id')->first();
        DB::table('leads')->where('id', $imp->id)->update(['history_imported_at' => now()->subDays(90)]);

        $this->actingAs($a['admin']);
        $data = $this->getJson('/api/v1/sales/capacity')->assertOk()->json('data');
        $rows = collect($data['people'])->keyBy(fn ($r) => $r['user']['id']);

        $this->assertSame(3, $rows[$one->uuid]['received']);
        $this->assertSame(15, $rows[$two->uuid]['received']);
        $this->assertSame(18, $data['fairness']['received']);
        $this->assertSame(25.0, (float) $rows[$one->uuid]['expected_share']);
        $this->assertSame(75.0, (float) $rows[$two->uuid]['expected_share']);
        $this->assertTrue($data['fairness']['balanced'] === false || $data['fairness']['balanced'] === true);

        // Each number opens a list of its own length.
        foreach ([$one, $two] as $rep) {
            $list = $this->getJson('/api/v1/leads?assigned_to='.$rep->uuid.'&assigned_from='.$data['fairness']['since'].'&per_page=100')->assertOk()->json('data');
            $this->assertCount($rows[$rep->uuid]['received'], $list);
        }

        // Another workspace's 40 hand-outs change nothing here.
        $this->assertCount(2, $data['people']);
    }

    public function test_too_few_hand_outs_give_no_verdict(): void
    {
        $a = $this->provisionTenant('Fair few');
        $this->hand($a, $this->makeUser($a['tenant']), 2);

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/sales/capacity')->assertOk()->json('data');

        $this->assertNull($data['fairness']['balanced']);
        $this->assertNull($data['fairness']['widest_gap']);
    }

    public function test_an_even_split_by_weight_is_balanced_and_a_lopsided_one_is_not(): void
    {
        $a = $this->provisionTenant('Fair split');
        $x = $this->makeUser($a['tenant']);
        $y = $this->makeUser($a['tenant']);
        $this->hand($a, $x, 6);
        $this->hand($a, $y, 6);
        $this->assertTrue($this->actingAs($a['admin'])->getJson('/api/v1/sales/capacity')->json('data.fairness.balanced'));

        $this->hand($a, $x, 30);
        $this->assertFalse($this->getJson('/api/v1/sales/capacity')->json('data.fairness.balanced'));
    }
}
