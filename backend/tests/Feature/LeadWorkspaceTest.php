<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeadWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, ?int $owner, array $set = []): Lead
    {
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT), 'assigned_to' => $owner]));
        if ($set) {
            DB::table('leads')->where('id', $lead->id)->update($set);
        }

        return $lead->refresh();
    }

    public function test_the_workspace_says_how_long_why_late_what_is_coming_and_what_to_do(): void
    {
        $t = $this->provisionTenant('WS Co');
        $lead = $this->lead($t, $t['admin']->id, ['status' => 'qualified', 'first_contact_at' => now()->subDays(9), 'last_contact_at' => now()->subDays(9), 'stage_entered_at' => now()->subDays(6), 'next_follow_up_at' => now()->subDay(), 'deal_value_minor' => 500000]);
        $this->asTenant($t['tenant'], fn () => Task::create(['lead_id' => $lead->id, 'assigned_to' => $t['admin']->id, 'title' => 'إرسال العرض', 'due_at' => now()->addDay(), 'status' => 'open', 'priority' => 'normal']));

        $d = $this->actingAs($t['admin'])->getJson('/api/v1/leads/'.$lead->uuid.'/workspace')->assertOk()->json('data');

        $this->assertSame('qualified', $d['stage']['status']);
        $this->assertSame(6, $d['stage']['dwell_days']);
        $this->assertTrue($d['stage']['stalled'] || $d['delay'] !== null);
        $this->assertSame('overdue', $d['delay']['key']);
        $this->assertTrue($d['opportunity']['is_opportunity']);
        $this->assertSame(500000, $d['opportunity']['value_minor']);
        $kinds = collect($d['upcoming_actions'])->pluck('kind')->all();
        $this->assertContains('follow_up', $kinds);
        $this->assertContains('task', $kinds);
        $this->assertNotEmpty($d['next_action']['reason']);
        $this->assertNotEmpty($d['past_actions']);
    }

    public function test_a_lead_of_another_workspace_or_another_rep_is_not_readable(): void
    {
        $a = $this->provisionTenant('WS A');
        $b = $this->provisionTenant('WS B');
        $rep = $this->asTenant($a['tenant'], fn () => User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => 'sales', 'is_active' => true]));
        $mine = $this->lead($a, $rep->id);
        $theirs = $this->lead($a, $a['admin']->id);

        $this->actingAs($rep)->getJson('/api/v1/leads/'.$mine->uuid.'/workspace')->assertOk();
        $this->actingAs($rep)->getJson('/api/v1/leads/'.$theirs->uuid.'/workspace')->assertForbidden();
        $this->actingAs($b['admin'])->getJson('/api/v1/leads/'.$mine->uuid.'/workspace')->assertNotFound();
    }

    public function test_the_workspace_names_the_source_family_and_leaves_the_campaign_empty_when_none_is_linked(): void
    {
        $t = $this->provisionTenant('WS Src');
        $lead = $this->lead($t, $t['admin']->id, ['platform' => 'snap']);

        $d = $this->actingAs($t['admin'])->getJson('/api/v1/leads/'.$lead->uuid.'/workspace')->assertOk()->json('data.source');

        $this->assertSame('snapchat', $d['family']);
        $this->assertNull($d['campaign']);
        $this->assertNull($d['ad']);
    }
}
