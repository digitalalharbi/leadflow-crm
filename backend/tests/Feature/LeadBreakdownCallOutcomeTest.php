<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * How the latest logged attempt came out, as a breakdown and a list filter: each row is the length of its list, a lead nobody tried
 * is one row with no link (counted, not hidden), an automatic attempt (no person) is not an outcome, and another workspace is in none.
 */
class LeadBreakdownCallOutcomeTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** @param  list<array{0:?string,1:bool,2:int}>  $attempts  outcome, by a person, minutes ago */
    private function lead(array $t, array $attempts): void
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'ع '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (45000000 + $this->n), 8, '0', STR_PAD_LEFT), 'status' => 'new']));
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);

        foreach ($attempts as [$outcome, $byPerson, $minutes]) {
            DB::table('lead_activities')->insert(['uuid' => (string) Str::uuid(), 'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id, 'user_id' => $byPerson ? $t['admin']->id : null, 'type' => 'called', 'attempt_outcome' => $outcome, 'created_at' => now()->subMinutes($minutes), 'updated_at' => now()->subMinutes($minutes)]);
        }
    }

    public function test_each_row_is_the_length_of_its_list_the_latest_attempt_wins_and_workspaces_are_walled(): void
    {
        $a = $this->provisionTenant('Outcome A');
        $b = $this->provisionTenant('Outcome B');
        $this->lead($a, [['no_answer', true, 60], ['reached', true, 10]]);   // the latest wins: reached
        $this->lead($a, [['reached', true, 30]]);
        $this->lead($a, [['no_answer', true, 30]]);
        $this->lead($a, [['busy', false, 5]]);                              // an automatic attempt is not a person's outcome
        $this->lead($a, []);
        foreach (range(1, 6) as $i) {
            $this->lead($b, [['reached', true, $i]]);
        }

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=call_outcome')->assertOk()->json('data');
        $this->assertSame(5, $data['total'], "only this workspace's 5");
        $rows = collect($data['rows']);
        $this->assertSame(2, $rows->firstWhere('value', 'reached')['count']);
        $this->assertSame(1, $rows->firstWhere('value', 'no_answer')['count']);
        $this->assertSame(2, $rows->firstWhere('value', null)['count'], 'not tried by a person is counted, with no link');
        $this->assertNull($rows->firstWhere('value', 'busy'));

        foreach ($rows as $row) {
            if ($row['href'] === null) {
                $this->assertNull($row['value']);

                continue;
            }

            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($row['count'], $list, "{$row['value']}");
        }
    }
}
