<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StageDwellTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** A lead with a trail of stage changes, each `[to, days ago]`. */
    private function walked(array $t, string $now, array $trail, ?int $owner = null): Lead
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (31000000 + $this->n), 8, '0', STR_PAD_LEFT), 'assigned_to' => $owner ?? $t['admin']->id]));
        DB::table('leads')->where('id', $lead->id)->update(['status' => $now, 'first_contact_at' => now()->subDays(60)]);

        foreach ($trail as [$to, $daysAgo]) {
            DB::table('lead_activities')->insert(['uuid' => (string) str()->uuid(), 'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id, 'type' => 'status_changed', 'meta' => json_encode(['to' => $to]), 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)]);
        }

        return $lead;
    }

    private function stage(array $data, string $stage): array
    {
        return collect($data['stages'])->firstWhere('stage', $stage);
    }

    public function test_it_reports_how_long_stays_lasted_and_how_long_the_waiting_ones_have_waited(): void
    {
        $t = $this->provisionTenant('Dwell Co');
        // contacted for 2 days then qualified; contacted for 4 days then qualified; one still in contacted for 10 days.
        $this->walked($t, 'qualified', [['contacted', 10], ['qualified', 8]]);
        $this->walked($t, 'qualified', [['contacted', 20], ['qualified', 16]]);
        $this->walked($t, 'contacted', [['contacted', 10]]);

        $data = $this->actingAs($t['admin'])->getJson('/api/v1/pipeline/dwell')->assertOk()->json('data');
        $contacted = $this->stage($data, 'contacted');

        $this->assertSame(2, $contacted['left']['count']);
        $this->assertEquals(3.0, $contacted['left']['median_days']);
        $this->assertSame(1, $contacted['waiting']['count']);
        $this->assertEquals(10.0, $contacted['waiting']['median_days']);
        // A stage nobody changed into is a dash, never zero.
        $this->assertNull($this->stage($data, 'negotiation')['left']);
        $this->assertNull($this->stage($data, 'negotiation')['waiting']);
    }

    public function test_a_rep_reads_only_the_stays_of_their_own_leads_and_another_workspace_is_never_counted(): void
    {
        $a = $this->provisionTenant('Dwell A');
        $b = $this->provisionTenant('Dwell B');
        $rep = $this->asTenant($a['tenant'], fn () => User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => 'sales', 'is_active' => true]));

        $this->walked($a, 'contacted', [['contacted', 5]], $a['admin']->id);
        $this->walked($a, 'contacted', [['contacted', 7]], $rep->id);
        $this->walked($b, 'contacted', [['contacted', 9]]);
        $this->walked($b, 'contacted', [['contacted', 9]]);

        $admin = $this->actingAs($a['admin'])->getJson('/api/v1/pipeline/dwell')->assertOk()->json('data');
        $this->assertSame(2, $this->stage($admin, 'contacted')['waiting']['count']);

        $mine = $this->actingAs($rep)->getJson('/api/v1/pipeline/dwell')->assertOk()->json('data');
        $this->assertSame(1, $this->stage($mine, 'contacted')['waiting']['count']);
        $this->assertEquals(7.0, $this->stage($mine, 'contacted')['waiting']['median_days']);
    }
}
