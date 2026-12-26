<?php

namespace Tests\Feature;

use App\Domain\Automation\Thresholds;
use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StalledDwellAgreementTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function lead(array $t, array $set): Lead
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (52000000 + $this->n), 8, '0', STR_PAD_LEFT), 'assigned_to' => $t['admin']->id]));
        DB::table('leads')->where('id', $lead->id)->update($set);

        return $lead;
    }

    public function test_a_lead_stuck_in_one_stage_is_stalled_even_if_touched_and_the_count_equals_the_list_it_opens(): void
    {
        $a = $this->provisionTenant('Stall A');
        $b = $this->provisionTenant('Stall B');
        $recent = now()->subHour();

        // Touched an hour ago but in the same stage for 20 days (limit 3 x 3): stalled.
        $stuck = $this->lead($a, ['status' => 'contacted', 'first_contact_at' => now()->subDays(25), 'last_contact_at' => $recent, 'stage_entered_at' => now()->subDays(20)]);
        // Touched and moved recently: not stalled.
        $this->lead($a, ['status' => 'contacted', 'first_contact_at' => now()->subDays(2), 'last_contact_at' => $recent, 'stage_entered_at' => now()->subDays(2)]);
        // Untouched for ten days: stalled by the old rule, still.
        $idle = $this->lead($a, ['status' => 'new', 'last_contact_at' => now()->subDays(10), 'stage_entered_at' => now()->subDays(10)]);
        // Stuck but something is scheduled ahead: not stalled.
        $this->lead($a, ['status' => 'contacted', 'first_contact_at' => now()->subDays(25), 'last_contact_at' => $recent, 'stage_entered_at' => now()->subDays(20), 'next_follow_up_at' => now()->addDay()]);
        // The other workspace has its own stuck lead; it is never counted here.
        $this->lead($b, ['status' => 'contacted', 'first_contact_at' => now()->subDays(25), 'last_contact_at' => $recent, 'stage_entered_at' => now()->subDays(20)]);

        $counted = $this->asTenant($a['tenant'], fn () => LeadCounters::apply(Lead::query(), 'stalled')->count());
        $this->assertSame(2, $counted);

        $list = $this->actingAs($a['admin'])->getJson('/api/v1/leads?stalled=1&per_page=50')->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();
        $this->assertCount($counted, $ids);
        $this->assertContains($stuck->uuid, $ids);
        $this->assertContains($idle->uuid, $ids);
    }

    public function test_the_stage_limit_is_the_workspaces_own_and_never_reaches_another(): void
    {
        $a = $this->provisionTenant('Factor A');
        $b = $this->provisionTenant('Factor B');
        $recent = now()->subHour();
        $stuck = ['status' => 'contacted', 'first_contact_at' => now()->subDays(25), 'last_contact_at' => $recent, 'stage_entered_at' => now()->subDays(20)];
        $this->lead($a, $stuck);
        $this->lead($b, $stuck);

        // Ten times the untouched limit (3 days) is 30 days: 20 days in the stage is not yet stuck, in A only.
        DB::table('tenant_settings')->updateOrInsert(['tenant_id' => $a['tenant']->id], ['stalled_stage_factor' => 10]);
        Thresholds::flush();
        $a['tenant'] = $a['tenant']->fresh();

        $this->assertSame(0, $this->asTenant($a['tenant'], fn () => LeadCounters::apply(Lead::query(), 'stalled')->count()));
        $this->assertSame(1, $this->asTenant($b['tenant'], fn () => LeadCounters::apply(Lead::query(), 'stalled')->count()));

        $this->actingAs($a['admin'])->patchJson('/api/v1/settings', ['stalled_stage_factor' => 25])->assertStatus(422);
    }
}
