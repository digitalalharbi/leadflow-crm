<?php

namespace Tests\Feature;

use App\Domain\Agents\BudgetShift;
use App\Models\ActionProposal;
use App\Models\Campaign;
use App\Models\ClientRule;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Budget moves from a campaign at its limit to the best one against its own goal: only as a proposal, only inside the guards. */
class BudgetShiftTest extends TestCase
{
    use RefreshDatabase;

    private function camp(array $t, string $name, array $attrs, int $spendPerDay, int $qualified = 0): Campaign
    {
        return $this->asTenant($t['tenant'], function () use ($name, $attrs, $spendPerDay, $qualified) {
            Integration::firstOrCreate(['provider' => 'meta'], ['name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 't'], 'is_active' => true]);
            $c = Campaign::create($attrs + ['platform' => 'meta', 'external_id' => 'bs'.self::uniqueDigits(6), 'name' => $name, 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]);
            foreach (range(1, 5) as $d) {
                MetricSnapshot::create(['campaign_id' => $c->id, 'platform' => 'meta', 'level' => 'campaign', 'date' => now()->subDays($d)->toDateString(), 'spend_minor' => $spendPerDay, 'impressions' => 1000, 'clicks' => 20]);
            }
            for ($i = 0; $i < $qualified; $i++) {
                $l = Lead::create(['full_name' => "ع {$i}", 'phone_normalized' => '+9665088'.self::uniqueDigits(5), 'status' => 'qualified', 'campaign_ref_id' => $c->id]);
                DB::table('leads')->where('id', $l->id)->update(['created_at' => now()->subDays(2)]);
            }

            return $c;
        });
    }

    private function world(string $name): array
    {
        $t = $this->provisionTenant($name);
        $this->asTenant($t['tenant'], fn () => ClientRule::create(['target_cpql_minor' => 20000, 'max_budget_change_pct' => 20]));

        return $t;
    }

    public function test_the_remainder_of_a_campaign_at_its_limit_goes_to_the_best_one_as_a_proposal_that_waits(): void
    {
        $a = $this->world('Shift A');
        $b = $this->world('Shift B');
        $this->camp($a, 'مصدر', ['lifetime_budget_minor' => 51000], 10000);                       // 98% spent, 1000 left
        $good = $this->camp($a, 'هدف جيد', ['lifetime_budget_minor' => 900000], 10000, 5);       // cpql 500/5 = 100 < goal 200
        $this->camp($a, 'هدف بلا حد', [], 10000, 5);                                              // no total limit: never a target
        // Workspace B has the same shape: its campaigns never move A's budget and A's never move B's.
        $this->camp($b, 'مصدر ب', ['lifetime_budget_minor' => 50000], 10000);

        $proposals = $this->asTenant($a['tenant'], fn () => app(BudgetShift::class)->propose());

        $this->assertCount(1, $proposals);
        $this->assertSame('update_budget', $proposals[0]->action);
        $this->assertSame($good->id, $proposals[0]->campaign_id);
        $this->assertGreaterThan(10000, $proposals[0]->payload['daily_budget_minor']);
        $this->assertLessThanOrEqual(12000, $proposals[0]->payload['daily_budget_minor'], 'inside the client\'s 20%');
        $this->assertNotSame('executed', $proposals[0]->status);
        $this->assertSame(10000, $good->fresh()->daily_budget_minor, 'nothing changed before approval');

        $this->assertSame([], $this->asTenant($b['tenant'], fn () => app(BudgetShift::class)->propose()), 'B has no target');
        $this->assertSame(0, $this->asTenant($b['tenant'], fn () => ActionProposal::query()->count()));
    }

    public function test_guards_no_limit_no_goal_ended_or_exhausted_targets_and_no_sample_move_nothing(): void
    {
        $a = $this->world('Guard A');
        $this->camp($a, 'مصدر', ['lifetime_budget_minor' => 50000], 10000);
        $this->camp($a, 'منتهية', ['lifetime_budget_minor' => 900000, 'ends_at' => now()->subDay()], 10000, 5);
        $this->camp($a, 'عند حدها', ['lifetime_budget_minor' => 50000], 10000, 5);
        $this->camp($a, 'عينة قليلة', ['lifetime_budget_minor' => 900000], 10000, 1);
        $this->camp($a, 'أغلى من الهدف', ['lifetime_budget_minor' => 900000], 10000, 2);

        $this->assertSame([], $this->asTenant($a['tenant'], fn () => app(BudgetShift::class)->propose()));

        $c = $this->world('Guard C'); // no goal: delete it
        $this->asTenant($c['tenant'], fn () => ClientRule::query()->delete());
        $this->camp($c, 'مصدر', ['lifetime_budget_minor' => 50000], 10000);
        $this->camp($c, 'هدف', ['lifetime_budget_minor' => 900000], 10000, 5);
        $this->assertSame([], $this->asTenant($c['tenant'], fn () => app(BudgetShift::class)->propose()), 'no goal, no guess');
    }

    public function test_the_move_never_exceeds_what_is_left_of_the_source(): void
    {
        $a = $this->world('Cap A');
        $this->camp($a, 'مصدر', ['lifetime_budget_minor' => 50700], 10000);   // 700 left
        $good = $this->camp($a, 'هدف', ['lifetime_budget_minor' => 900000], 10000, 5);

        $p = $this->asTenant($a['tenant'], fn () => app(BudgetShift::class)->propose());

        $this->assertCount(1, $p);
        $this->assertLessThanOrEqual(700, ($p[0]->payload['daily_budget_minor'] - 10000) * 7, 'extra over the days left stays inside the remainder');
    }
}
