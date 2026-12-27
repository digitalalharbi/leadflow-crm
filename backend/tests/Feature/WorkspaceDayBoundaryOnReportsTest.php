<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The ad hierarchy, the ad figures and the dashboard cut a period by the workspace's calendar day, like the list: 20:30 UTC and
 * 21:30 UTC on the 26th are the 26th and the 27th in Riyadh and both the 26th in UTC. Fixed dates, two zones side by side.
 */
class WorkspaceDayBoundaryOnReportsTest extends TestCase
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

        // Two leads of one campaign: 23:30 on the 26th and 00:30 on the 27th in Riyadh.
        $this->asTenant($t['tenant'], function () use ($t) {
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => 'C1', 'name' => 'حملة', 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);

            foreach (['2026-12-26', '2026-12-27'] as $day) {
                MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $campaign->id, 'date' => $day, 'spend_minor' => 1000, 'impressions' => 100, 'clicks' => 10, 'leads' => 1, 'currency' => 'SAR']);
            }

            foreach (['2026-12-26 20:30:00', '2026-12-26 21:30:00'] as $at) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'C1', 'campaign_ref_id' => $campaign->id, 'assigned_to' => $t['admin']->id]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => $at]);
                LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'provider_lead_id' => 'pl-'.$lead->id, 'received_at' => $at, 'was_duplicate' => false]);
            }
        });

        return $t;
    }

    /** @return array{0:array,1:array} Riyadh workspace and UTC workspace */
    private function both(): array
    {
        return [$this->workspace('Reports R', 'Asia/Riyadh'), $this->workspace('Reports U', 'UTC')];
    }

    public function test_the_ad_hierarchy_cuts_the_period_by_the_workspace_day(): void
    {
        [$r, $u] = $this->both();
        $leads = fn (array $t, string $day) => (int) collect($this->actingAs($t['admin'])->getJson("/api/v1/ad-hierarchy?level=campaign&hier[source]=meta&date_from={$day}&date_to={$day}")->assertOk()->json('data.rows'))->sum('leads');

        $this->assertSame([1, 1], [$leads($r, '2026-12-26'), $leads($r, '2026-12-27')]);
        $this->assertSame([2, 0], [$leads($u, '2026-12-26'), $leads($u, '2026-12-27')]);
    }

    public function test_the_ad_figures_cut_the_period_by_the_workspace_day(): void
    {
        [$r, $u] = $this->both();
        $leads = function (array $t, string $day) {
            $rows = $this->actingAs($t['admin'])->getJson("/api/v1/ad-kpis?level=campaign&from={$day}&to={$day}")->assertOk()->json('data.rows');

            return (int) collect($rows)->firstWhere('external_id', 'C1')['kpis']['leads']['value'];
        };

        $this->assertSame([1, 1], [$leads($r, '2026-12-26'), $leads($r, '2026-12-27')]);
        $this->assertSame([2, 0], [$leads($u, '2026-12-26'), $leads($u, '2026-12-27')]);
    }

    public function test_the_dashboard_cuts_the_period_by_the_workspace_day(): void
    {
        [$r, $u] = $this->both();
        $total = fn (array $t, string $day) => (int) $this->actingAs($t['admin'])->getJson("/api/v1/dashboard?date_from={$day}&date_to={$day}")->assertOk()->json('data.summary.total_leads');

        $this->assertSame([1, 1], [$total($r, '2026-12-26'), $total($r, '2026-12-27')]);
        $this->assertSame([2, 0], [$total($u, '2026-12-26'), $total($u, '2026-12-27')]);
    }
}
