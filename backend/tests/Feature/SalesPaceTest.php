<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Domain\Sales\SalesPace;
use App\Models\Lead;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Today's and this week's work per person and team against the month's goal: every figure is the length of the list its link opens,
 * a rep sees only their own row, a partner none, and another workspace's leads and people are in no row.
 */
class SalesPaceTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function rep(array $t): User
    {
        return $this->asTenant($t['tenant'], fn () => User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => 'sales', 'is_active' => true]));
    }

    private function lead(array $t, int $owner, array $raw = []): void
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'ع '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (43000000 + $this->n), 8, '0', STR_PAD_LEFT), 'assigned_to' => $owner]));
        DB::table('leads')->where('id', $lead->id)->update($raw);
    }

    public function test_every_cell_is_the_length_of_its_list_a_rep_sees_only_their_row_and_workspaces_are_walled(): void
    {
        $a = $this->provisionTenant('Pace A');
        $b = $this->provisionTenant('Pace B');
        [$r1, $r2] = [$this->rep($a), $this->rep($a)];
        $rb = $this->rep($b);

        // The window's own "today" (the workspace's clock), so the test does not depend on what hour it is run.
        $today = Carbon::parse($this->actingAs($a['admin'])->getJson('/api/v1/sales/pace')->assertOk()->json('data.to').' 12:00:00');
        $this->lead($a, $r1->id, ['created_at' => $today, 'first_attempt_at' => $today, 'first_reached_at' => $today]);
        $this->lead($a, $r1->id, ['created_at' => $today, 'first_attempt_at' => $today]);
        $this->lead($a, $r1->id, ['created_at' => $today->copy()->subDays(40), 'status' => 'won', 'won_at' => $today, 'first_contact_at' => $today->copy()->subDays(39)]);
        // Half past midnight on the workspace's day is still the previous day in UTC: it belongs to today, and its list must say so.
        $tz = LeadCounters::timezoneFor($a['admin']);
        $this->lead($a, $r1->id, ['created_at' => Carbon::parse($today->toDateString().' 00:30:00', $tz)->utc()]);
        $this->lead($a, $r2->id, ['created_at' => $today]);
        $this->lead($b, $rb->id, ['created_at' => $today, 'first_attempt_at' => $today, 'status' => 'won', 'won_at' => $today, 'first_contact_at' => $today]);

        $month = $today->format('Y-m');
        $this->actingAs($a['admin'])->putJson('/api/v1/sales/goals', ['period' => $month, 'metric' => 'won', 'user' => $r1->uuid, 'target' => 30])->assertOk();
        $team = $this->actingAs($a['admin'])->postJson('/api/v1/sales/teams', ['name' => 'فريق', 'members' => [$r1->uuid, $r2->uuid]])->assertCreated()->json('data');

        foreach (['day', 'week'] as $window) {
            $data = $this->actingAs($a['admin'])->getJson('/api/v1/sales/pace?window='.$window)->assertOk()->json('data');
            $this->assertNotEmpty($data['rows']);

            foreach ($data['rows'] as $row) {
                foreach (['received', 'attempted', 'reached', 'won'] as $metric) {
                    $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row[$metric]['href'].'&per_page=100')->assertOk()->json('meta.total');
                    $this->assertSame($row[$metric]['count'], $list, "{$window} {$row['name']} {$metric}");
                }
            }

            $r1row = collect($data['rows'])->firstWhere('id', $r1->uuid);
            $this->assertSame(3, $r1row['received']['count'], 'the 00:30 lead of the workspace day is in');
            $this->assertSame(1, $r1row['reached']['count']);
            $this->assertSame(1, $r1row['won']['count'], 'won by the day it was won, not the day it arrived');
            $this->assertNotNull($r1row['expected_won']);
            $this->assertNull(collect($data['rows'])->firstWhere('id', $r2->uuid)['pace'], 'no goal is never a miss');
            $this->assertSame(4, collect($data['rows'])->firstWhere('id', $team['id'])['received']['count']);
            $this->assertNull(collect($data['rows'])->firstWhere('id', $rb->uuid), "workspace B's rep is not here");
        }

        // The summary section is the same calculation: one line per person with a figure, each linked to the list behind it.
        $section = app(SalesPace::class)->digestSection($a['admin'], CarbonImmutable::parse($today->toDateString()));
        $this->assertNotNull($section);
        $this->assertCount(count($section['items']), $section['links']);
        $this->assertStringContainsString((string) $r1->name, implode(' ', $section['items']));
        $this->assertStringContainsString('وصل 3', collect($section['items'])->first(fn ($i) => str_contains($i, (string) $r1->name)));

        $mine = $this->actingAs($r1)->getJson('/api/v1/sales/pace')->assertOk()->json('data.rows');
        $this->assertCount(1, $mine);
        $this->assertSame($r1->uuid, $mine[0]['id']);

        $other = $this->actingAs($b['admin'])->getJson('/api/v1/sales/pace')->assertOk()->json('data.rows');
        $this->assertNull(collect($other)->firstWhere('id', $r1->uuid));
    }
}
