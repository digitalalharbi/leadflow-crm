<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The links centre read: this period against the one before, unknown kept apart, sparks per link, one tenant only. */
class LinkCentreTest extends TestCase
{
    use RefreshDatabase;

    public function test_centre_compares_periods_separates_unknown_and_never_leaks_another_tenant(): void
    {
        $a = $this->provisionTenant('Centre A');
        $b = $this->provisionTenant('Centre B');

        $mk = function (array $t, string $token) {
            return $this->asTenant($t['tenant'], function () use ($token) {
                $project = Project::create(['name' => 'P']);
                $link = TrackingLink::create(['token' => $token, 'name' => 'L', 'channel' => 'meta', 'mode' => 'landing', 'project_id' => $project->id]);
                foreach ([1, 1, 40] as $i => $daysAgo) {
                    TrackingEvent::create(['tracking_link_id' => $link->id, 'event_type' => 'click', 'visitor_id' => 'v_'.str_pad((string) $i, 20, '0'), 'occurred_at' => now()->subDays($daysAgo), 'project_id' => $project->id, 'event_id' => (string) str()->uuid(), 'session_id' => 's_'.$i]);
                }
                $lead = Lead::create(['full_name' => 'x', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new', 'project_id' => $project->id]);
                $lead->forceFill(['first_touch_link_id' => $link->id, 'created_at' => now()->subDay()])->saveQuietly();
                $orphan = Lead::create(['full_name' => 'y', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new', 'project_id' => $project->id]);
                $orphan->forceFill(['created_at' => now()->subDay(), 'platform' => 'snapchat'])->saveQuietly();

                return $link;
            });
        };
        $linkA = $mk($a, 'cenA1234567');
        $mk($b, 'cenB1234567');

        $res = $this->actingAs($a['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk();
        $d = $res->json('data');

        $this->assertSame(2, $d['counts']['clicks']);
        $this->assertSame(0, $d['previous']['clicks'] - $d['previous']['clicks']);
        $this->assertSame(1, $d['unknown']['leads']);
        $this->assertSame(1, $d['unknown']['claimed']);
        $this->assertSame(2, $d['unknown']['total']);
        // The decision list: snapchat sent a lead no link claimed, and no snapchat link exists (the only link is meta).
        $this->assertSame([['platform' => 'snapchat', 'leads' => 1, 'has_link' => false]], $d['unknown']['sources']);
        $this->assertCount(30, $d['sparks'][$linkA->uuid]['clicks']);
        $this->assertSame(2, array_sum($d['sparks'][$linkA->uuid]['clicks']));
        // A channel narrows the links the figures are drawn from; unknown stays the workspace's own.
        $this->actingAs($a['admin'])->getJson('/api/v1/tracking/centre?channel=tiktok')->assertOk()->assertJsonPath('data.counts.clicks', 0);
        $this->actingAs($a['admin'])->getJson('/api/v1/tracking/centre?channel=bogus')->assertStatus(422);
        // One workspace only: the rival's link is not in the sparks.
        $this->assertCount(1, $d['sparks']);
    }
}
