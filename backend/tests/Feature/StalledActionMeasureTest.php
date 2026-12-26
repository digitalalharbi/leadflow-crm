<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Clearing the stalled, end to end: the proposal from the capacity board is measured on the stalled count, and the
 * count is the workspace's own: another workspace's stalled leads are never in the baseline.
 */
class StalledActionMeasureTest extends TestCase
{
    use RefreshDatabase;

    private function stalled(array $t, int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665041'.self::uniqueDigits(5), 'assigned_to' => $t['admin']->id]));
            DB::table('leads')->where('id', $lead->id)->update(['status' => 'contacted', 'first_contact_at' => now()->subDays(30), 'last_contact_at' => now()->subDays(20), 'stage_entered_at' => now()->subDays(20)]);
            $ids[] = $lead->id;
        }

        return $ids;
    }

    public function test_the_stalled_proposal_is_measured_on_the_workspaces_own_count_and_improves_when_follow_ups_are_scheduled(): void
    {
        $a = $this->provisionTenant('Stalled Act A');
        $b = $this->provisionTenant('Stalled Act B');
        $mine = $this->stalled($a, 3);
        $this->stalled($b, 5);

        $action = $this->actingAs($a['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => 'insight', 'signal_ref' => 'capacity:stalled', 'reason' => '3 راكدون', 'action' => 'follow_up', 'metric' => 'stalled', 'owner_role' => 'manager',
        ])->assertCreated()->json('data.action');

        $approved = $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/approve")->assertOk()->json('data.action');
        $this->assertSame(3, $approved['baseline'], "workspace B's stalled leads are not counted");

        $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/execute")->assertOk();
        // Following them up is scheduling the next step.
        DB::table('leads')->whereIn('id', array_slice($mine, 0, 2))->update(['next_follow_up_at' => now()->addDay()]);

        $measured = $this->actingAs($a['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/measure")->assertOk()->json('data');
        $this->assertSame(1, $measured['measure']['after']);
        $this->assertTrue($measured['measure']['improved']);
    }

    public function test_another_workspace_cannot_see_or_step_the_proposal(): void
    {
        $a = $this->provisionTenant('Stalled Iso A');
        $b = $this->provisionTenant('Stalled Iso B');

        $action = $this->actingAs($a['admin'])->postJson('/api/v1/recommended-actions', [
            'signal_kind' => 'insight', 'signal_ref' => 'capacity:stalled', 'reason' => 'x', 'action' => 'follow_up', 'metric' => 'stalled',
        ])->assertCreated()->json('data.action');

        $this->actingAs($b['admin'])->postJson("/api/v1/recommended-actions/{$action['id']}/approve")->assertNotFound();
        $this->assertCount(0, $this->actingAs($b['admin'])->getJson('/api/v1/recommended-actions')->json('data.actions'));
    }
}
