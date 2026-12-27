<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * "From / to" are the workspace's own calendar days, so "yesterday" in Riyadh starts at 21:00 UTC; and "since the campaign went live"
 * starts at the workspace day of its start. Fixed dates only: no clock arithmetic. A breakdown row keeps the filter, so its count is
 * the length of the list it opens.
 */
class WorkspaceDayFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class, LeadStageChanged::class, LeadWon::class]);
    }

    private function workspace(string $name, string $zone): array
    {
        $t = $this->provisionTenant($name);
        $this->asTenant($t['tenant'], fn () => $t['tenant']->settings->forceFill(['timezone' => $zone])->save());
        $t['admin']->refresh();

        return $t;
    }

    private function lead(array $t, string $createdUtc, ?Campaign $campaign = null): string
    {
        return $this->asTenant($t['tenant'], function () use ($t, $createdUtc, $campaign) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $t['admin']->id]);
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => $createdUtc] + ($campaign ? ['campaign_ref_id' => $campaign->id] : []));

            return $lead->uuid;
        });
    }

    private function uuids(array $t, string $query): array
    {
        return collect($this->actingAs($t['admin'])->getJson('/api/v1/leads?per_page=100&'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function test_a_day_is_the_workspaces_day_not_the_utc_date(): void
    {
        $riyadh = $this->workspace('Day R', 'Asia/Riyadh');
        $utc = $this->workspace('Day U', 'UTC');

        // 20:30 UTC is 23:30 on the 26th in Riyadh; 21:30 UTC is 00:30 on the 27th.
        $lateR = $this->lead($riyadh, '2026-12-26 20:30:00');
        $earlyR = $this->lead($riyadh, '2026-12-26 21:30:00');
        $lateU = $this->lead($utc, '2026-12-26 20:30:00');
        $earlyU = $this->lead($utc, '2026-12-26 21:30:00');

        $this->assertSame([$lateR], $this->uuids($riyadh, 'date_from=2026-12-26&date_to=2026-12-26'));
        $this->assertSame([$earlyR], $this->uuids($riyadh, 'date_from=2026-12-27&date_to=2026-12-27'));
        $this->assertEqualsCanonicalizing([$lateU, $earlyU], $this->uuids($utc, 'date_from=2026-12-26&date_to=2026-12-26'));
        $this->assertSame([], $this->uuids($utc, 'date_from=2026-12-27&date_to=2026-12-27'));
    }

    public function test_since_launch_starts_at_the_workspace_day_of_the_start_and_the_breakdown_keeps_it(): void
    {
        $a = $this->workspace('Launch A', 'Asia/Riyadh');
        $b = $this->workspace('Launch B', 'Asia/Riyadh');
        $campaign = $this->asTenant($a['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'c1', 'name' => 'حملة', 'origin' => 'sync', 'starts_at' => '2026-12-20 12:00:00']));
        $other = $this->asTenant($b['tenant'], fn () => Campaign::create(['platform' => 'meta', 'external_id' => 'c2', 'name' => 'حملة', 'origin' => 'sync', 'starts_at' => '2026-12-20 12:00:00']));

        // The start is the 20th in Riyadh: 02:00 UTC that day is 05:00 the 20th (in); 20:00 UTC the 19th is 23:00 the 19th (out).
        $in = $this->lead($a, '2026-12-20 02:00:00', $campaign);
        $this->lead($a, '2026-12-19 20:00:00', $campaign);
        $later = $this->lead($a, '2026-12-25 10:00:00', $campaign);
        $this->lead($b, '2026-12-25 10:00:00', $other);

        $filter = 'campaign_ref[]='.$campaign->uuid;
        $this->assertCount(3, $this->uuids($a, $filter));
        $this->assertEqualsCanonicalizing([$in, $later], $this->uuids($a, $filter.'&since_launch=1'));
        $this->assertCount(3, $this->uuids($a, $filter.'&since_launch=0'));
        // Another workspace's campaign id matches nothing here.
        $this->assertSame([], $this->uuids($a, 'campaign_ref[]='.$other->uuid.'&since_launch=1'));

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=status&since_launch=1&campaign_ref[]='.$campaign->uuid)->assertOk()->json('data');
        foreach ($data['rows'] as $row) {
            $this->assertStringContainsString('since_launch=1', (string) $row['href']);
            $this->assertSame($row['count'], count($this->uuids($a, substr(str_replace('/leads?', '', (string) $row['href']), 0))));
        }
        $this->assertSame(2, $data['total']);
    }
}
