<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** "Today" is the workspace's day, not the server's: in Riyadh it starts at 21:00 UTC the evening before. */
class WorkspaceDayTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function arrived(Tenant $tenant, string $utc): Lead
    {
        return $this->asTenant($tenant, function () use ($utc) {
            $n = str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT);
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => "05123456{$n}", 'phone_normalized' => "+9665123456{$n}"]);
            $lead->forceFill(['created_at' => Carbon::parse($utc, 'UTC')])->saveQuietly();

            return $lead;
        });
    }

    public function test_a_lead_that_arrived_after_midnight_in_riyadh_counts_as_today(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 05:00', 'UTC'));
        $a = $this->provisionTenant('Night Realty');
        $a['tenant']->settings()->update(['timezone' => 'Asia/Riyadh']);
        $b = $this->provisionTenant('Other Realty');

        $this->arrived($a['tenant'], '2026-12-24 22:00');   // 01:00 today in Riyadh
        $this->arrived($a['tenant'], '2026-12-25 04:00');   // 07:00 today
        $this->arrived($a['tenant'], '2026-12-24 20:30');   // 23:30 yesterday
        $this->arrived($b['tenant'], '2026-12-25 04:30');   // another workspace: never counted

        $this->actingAs($a['admin'])->getJson('/api/v1/leads/overview')->assertOk()->assertJsonPath('data.health.today', 2);
        // The list behind the number is the same two leads.
        $this->assertCount(2, $this->actingAs($a['admin'])->getJson('/api/v1/leads?view=new_today')->assertOk()->json('data'));
    }

    public function test_the_follow_up_buckets_split_at_midnight_in_the_workspaces_zone(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 05:00', 'UTC'));
        $t = $this->provisionTenant('Evening Realty');
        $t['tenant']->settings()->update(['timezone' => 'Asia/Riyadh']);

        foreach (['2026-12-25 20:00', '2026-12-25 22:00'] as $due) {   // 23:00 today, 01:00 tomorrow
            $lead = $this->arrived($t['tenant'], '2026-12-25 04:00');
            $this->asTenant($t['tenant'], function () use ($lead, $due, $t) {
                FollowUp::create(['lead_id' => $lead->id, 'assigned_to' => $t['admin']->id, 'due_at' => Carbon::parse($due, 'UTC'), 'status' => FollowUp::PENDING]);
                $lead->forceFill(['next_follow_up_at' => Carbon::parse($due, 'UTC')])->saveQuietly();
            });
        }

        $counts = $this->actingAs($t['admin'])->getJson('/api/v1/follow-ups/counts')->assertOk()->json('data');
        $this->assertSame([1, 1], [$counts['today'], $counts['upcoming']]);

        // The list a number opens has the same length as the number.
        foreach (['today', 'upcoming'] as $bucket) {
            $this->assertCount(1, $this->actingAs($t['admin'])->getJson("/api/v1/leads?follow_up={$bucket}")->assertOk()->json('data'));
        }
    }
}
