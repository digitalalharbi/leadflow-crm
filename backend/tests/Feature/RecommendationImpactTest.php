<?php

namespace Tests\Feature;

use App\Domain\Access\RoutePermission;
use App\Enums\Role;
use App\Models\Anomaly;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Take-up, carry-out and the way the figure moved after; never a claim that the action caused it. */
class RecommendationImpactTest extends TestCase
{
    use RefreshDatabase;

    private function propose(array $t, string $signal): string
    {
        return $this->actingAs($t['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => $signal, 'reason' => 'سبب', 'action' => 'assign_leads', 'metric' => 'unassigned', 'owner_role' => 'sales_manager',
        ])->assertCreated()->json('data.action.id');
    }

    public function test_the_summary_counts_taken_up_carried_out_and_moved_and_says_it_is_not_causal(): void
    {
        $a = $this->provisionTenant('Impact A');
        $this->asTenant($a['tenant'], function () {
            for ($i = 0; $i < 3; $i++) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665041'.self::uniqueDigits(5), 'status' => 'new']);
            }
        });

        $done = $this->propose($a, 'anomaly');
        $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$done}/approve")->assertOk();
        $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$done}/execute")->assertOk();
        $this->asTenant($a['tenant'], fn () => Lead::query()->limit(2)->update(['assigned_to' => $a['admin']->id]));
        $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$done}/measure")->assertOk();

        $no = $this->propose($a, 'anomaly');
        $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$no}/dismiss")->assertOk();
        $this->propose($a, 'agent');

        $i = $this->actingAs($a['admin'])->getJson('/api/v1/recommended-actions/impact')->assertOk()->json('data.impact');

        $this->assertFalse($i['causal']);
        $this->assertSame([3, 1, 1, 1], [$i['proposed'], $i['executed'], $i['dismissed'], $i['moved_right']]);
        $this->assertSame(50.0, (float) $i['acceptance_pct']);
        $this->assertSame(100.0, (float) $i['execution_pct']);
        $this->assertSame(1, $i['measured']);
        $this->assertSame('anomaly', $i['by_signal'][0]['signal_kind']);
        $this->assertNull(collect($i['by_signal'])->firstWhere('signal_kind', 'agent')['acceptance_pct'], 'nothing decided is a dash, not a zero');
    }

    public function test_workspace_b_neither_sees_nor_is_counted_in_workspace_a_impact(): void
    {
        $a = $this->provisionTenant('Impact Iso A');
        $b = $this->provisionTenant('Impact Iso B');
        $this->propose($a, 'anomaly');

        $this->assertSame(0, $this->actingAs($b['admin'])->getJson('/api/v1/recommended-actions/impact')->assertOk()->json('data.impact.proposed'));
        $this->assertSame(1, $this->actingAs($a['admin'])->getJson('/api/v1/recommended-actions/impact')->json('data.impact.proposed'));
    }

    public function test_a_rep_is_refused_the_summary_and_the_route_has_an_area(): void
    {
        $a = $this->provisionTenant('Impact Rep');
        $rep = $this->makeUser($a['tenant'], Role::Sales);
        $this->actingAs($rep)->getJson('/api/v1/recommended-actions/impact')->assertForbidden();
        $this->assertSame('analytics.view', RoutePermission::for(Request::create('/api/v1/recommended-actions/impact', 'GET')));
    }

    public function test_a_recommendation_from_a_finding_carries_its_evidence_and_another_workspace_gets_nothing(): void
    {
        $a = $this->provisionTenant('Why A');
        $b = $this->provisionTenant('Why B');
        $finding = $this->asTenant($a['tenant'], fn () => Anomaly::create([
            'kind' => 'assignment_delay', 'subject' => '', 'detected_on' => now()->toDateString(), 'severity' => 'warning', 'observed' => 4, 'expected' => 0,
            'context' => ['frame' => ['confidence' => 'medium', 'period' => ['from' => '2026-12-01', 'to' => '2026-12-14'], 'evidence' => ['observed' => 4, 'expected' => 0, 'sample' => 4], 'link' => '/leads?assigned_to=unassigned']],
        ]));

        $mine = $this->actingAs($a['admin'])->postJson('/api/v1/recommended-actions', ['signal_kind' => 'anomaly', 'signal_ref' => $finding->uuid, 'reason' => 'سبب', 'action' => 'assign_leads', 'metric' => 'unassigned'])->assertCreated()->json('data.action.why');
        $this->assertSame('assignment_delay', $mine['source']);
        $this->assertSame('medium', $mine['confidence']);
        $this->assertSame(4, $mine['evidence']['observed']);

        $theirs = $this->actingAs($b['admin'])->postJson('/api/v1/recommended-actions', ['signal_kind' => 'anomaly', 'signal_ref' => $finding->uuid, 'reason' => 'سبب', 'action' => 'assign_leads', 'metric' => 'unassigned'])->assertCreated()->json('data.action.why');
        $this->assertNull($theirs, "workspace A's finding is not visible to B");
    }
}
