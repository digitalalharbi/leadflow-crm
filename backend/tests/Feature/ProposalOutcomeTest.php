<?php

namespace Tests\Feature;

use App\Domain\Actions\ProposalOutcomes;
use App\Enums\LeadStatus;
use App\Models\AdAccount;
use App\Models\Campaign;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\ProposalOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Before and after a carried-out proposal: whole lead counts, a dash until read, equal to the lists they open, per workspace. */
class ProposalOutcomeTest extends TestCase
{
    use RefreshDatabase;

    private function world(string $name): array
    {
        $t = $this->provisionTenant($name);
        $c = $this->asTenant($t['tenant'], function () {
            Integration::create(['provider' => 'meta', 'name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 'tok'], 'is_active' => true]);
            $account = AdAccount::create(['platform' => 'meta', 'external_id' => '9'.self::uniqueDigits(4), 'currency' => 'SAR']);

            return Campaign::create(['platform' => 'meta', 'external_id' => 'o'.self::uniqueDigits(5), 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000, 'ad_account_id' => $account->id]);
        });

        return [$t, $c];
    }

    private function leads(array $t, Campaign $c, int $n, int $qualified, int $daysAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($c, $n, $qualified, $daysAgo) {
            for ($i = 0; $i < $n; $i++) {
                $l = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => $i < $qualified ? LeadStatus::Qualified : LeadStatus::New, 'campaign_ref_id' => $c->id]);
                DB::table('leads')->where('id', $l->id)->update(['created_at' => now()->subDays($daysAgo)->setTime(12, 0)]);
            }
        });
    }

    private function execute(array $t, Campaign $c): string
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/action-proposals', ['action' => 'pause', 'campaign_id' => $c->uuid, 'reason' => 'اختبار'])->assertCreated()->json('data.proposal.id');
        $this->actingAs($t['admin'])->postJson("/api/v1/action-proposals/{$id}/approve")->assertOk();

        return $id;
    }

    private function outcome(array $t, string $id): ?array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/action-proposals')->assertOk()->json('data.proposals') ? collect($this->actingAs($t['admin'])->getJson('/api/v1/action-proposals')->json('data.proposals'))->firstWhere('id', $id)['outcome'] ?? null : null;
    }

    public function test_before_is_frozen_when_it_runs_after_is_a_dash_until_the_window_is_read_and_each_number_is_its_list(): void
    {
        [$t, $c] = $this->world('Out A');
        $this->leads($t, $c, 6, 2, 3);   // before
        $id = $this->execute($t, $c);

        $o = $this->outcome($t, $id);
        $this->assertSame('waiting', $o['state']);
        $this->assertSame(['leads' => 6, 'qualified' => 2], $o['before']);
        $this->assertNull($o['after'], 'not read yet: a dash, never zero');
        $this->assertNull($o['leads_change']);
        $this->assertNull($o['links']['after_leads']);

        // The window passes: leads that arrived after, and one more before-day lead that must not move the frozen reading.
        $this->leads($t, $c, 9, 4, 0);
        $this->asTenant($t['tenant'], fn () => ProposalOutcome::query()->update(['measure_at' => now()->subMinute(), 'after_to' => now()->toDateString()]));
        $this->assertSame(1, $this->asTenant($t['tenant'], fn () => app(ProposalOutcomes::class)->measureDue()));
        $this->assertSame(0, $this->asTenant($t['tenant'], fn () => app(ProposalOutcomes::class)->measureDue()), 'read once');

        $o = $this->outcome($t, $id);
        $this->assertSame('measured', $o['state']);
        $this->assertSame(['leads' => 9, 'qualified' => 4], $o['after']);
        $this->assertSame(3, $o['leads_change']);
        $this->assertSame(2, $o['qualified_change']);

        foreach (['before_leads' => 6, 'before_qualified' => 2, 'after_leads' => 9, 'after_qualified' => 4] as $key => $count) {
            $this->assertSame($count, $this->actingAs($t['admin'])->getJson('/api/v1'.$o['links'][$key])->assertOk()->json('meta.total'), "{$key} equals the list it opens");
        }
    }

    public function test_the_window_can_be_set_and_is_clamped(): void
    {
        config(['platform.proposal_outcome_window_days' => 14]);
        $this->assertSame(14, ProposalOutcomes::windowDays());
        config(['platform.proposal_outcome_window_days' => 0]);
        $this->assertSame(1, ProposalOutcomes::windowDays());
        config(['platform.proposal_outcome_window_days' => 99]);
        $this->assertSame(30, ProposalOutcomes::windowDays());
    }

    public function test_another_workspaces_leads_and_outcomes_never_mix(): void
    {
        [$a, $ca] = $this->world('Out A');
        [$b, $cb] = $this->world('Out B');
        $this->leads($a, $ca, 2, 0, 3);
        $this->leads($b, $cb, 20, 20, 3);
        $ida = $this->execute($a, $ca);
        $idb = $this->execute($b, $cb);

        $this->assertSame(['leads' => 2, 'qualified' => 0], $this->outcome($a, $ida)['before']);
        $this->assertSame(['leads' => 20, 'qualified' => 20], $this->outcome($b, $idb)['before']);
        $this->assertNull($this->outcome($a, $idb), "B's proposal is not in A's list");
        $this->assertSame(1, $this->asTenant($a['tenant'], fn () => ProposalOutcome::query()->count()));
    }

    public function test_a_proposal_that_did_not_run_has_no_outcome(): void
    {
        [$t, $c] = $this->world('Out A');
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/action-proposals', ['action' => 'pause', 'campaign_id' => $c->uuid, 'reason' => 'اختبار'])->assertCreated()->json('data.proposal.id');

        $this->assertNull($this->outcome($t, $id));
        $this->assertSame(0, $this->asTenant($t['tenant'], fn () => ProposalOutcome::query()->count()));
    }

    public function test_a_workspace_with_nothing_carried_out_costs_one_query_to_measure_and_the_list_costs_no_more_per_proposal(): void
    {
        [$t, $c] = $this->world('Out A');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(0, $this->asTenant($t['tenant'], fn () => app(ProposalOutcomes::class)->measureDue()));
        $this->assertCount(1, DB::getQueryLog(), 'nothing carried out: one look, no reads');

        $count = function () use ($t): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($t['admin'])->getJson('/api/v1/action-proposals')->assertOk();

            return count(DB::getQueryLog());
        };

        $this->execute($t, $c);
        $one = $count();

        foreach (range(1, 4) as $i) {
            $other = $this->asTenant($t['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'q'.$i.self::uniqueDigits(4), 'name' => 'ح'.$i, 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000, 'ad_account_id' => $c->ad_account_id]));
            $this->execute($t, $other);
        }

        $this->assertSame($one, $count(), 'five carried-out proposals cost the same queries as one');
    }
}
