<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\Project;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The period strip: each figure is the length of the list it opens, days are the workspace's, and another workspace is in none. */
class LeadPeriodsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function lead(array $t, Carbon $at): void
    {
        $this->n++;
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'ع '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (44000000 + $this->n), 8, '0', STR_PAD_LEFT), 'status' => 'new']));
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => $at->copy()->utc()]);
    }

    public function test_each_period_is_the_length_of_its_list_in_the_workspace_day_and_workspaces_are_walled(): void
    {
        $a = $this->provisionTenant('Periods A');
        $b = $this->provisionTenant('Periods B');
        $tz = LeadCounters::timezoneFor($a['admin']);
        $today = Carbon::now($tz)->startOfDay();

        $this->lead($a, $today->copy()->addMinutes(30));      // half past midnight, still the previous day in UTC
        $this->lead($a, $today->copy()->addHours(10));
        $this->lead($a, $today->copy()->subDay()->addHours(9));
        $this->lead($a, $today->copy()->subDays(5)->addHours(9));
        $this->lead($a, $today->copy()->subDays(20)->addHours(9));
        $this->lead($a, $today->copy()->subDays(60)->addHours(9));
        foreach ([0, 1, 3, 40] as $d) {
            $this->lead($b, $today->copy()->subDays($d)->addHours(9));
        }

        $rows = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/periods')->assertOk()->json('data.periods'))->keyBy('key');
        $this->assertSame([2, 1, 4, 5, 6], [$rows['today']['count'], $rows['yesterday']['count'], $rows['last7']['count'], $rows['last30']['count'], $rows['since_launch']['count']]);

        foreach ($rows as $key => $row) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($row['count'], $list, "{$key} is not the list it opens");
        }

        $empty = $this->provisionTenant('Periods C');
        $none = collect($this->actingAs($empty['admin'])->getJson('/api/v1/analytics/periods')->assertOk()->json('data.periods'))->keyBy('key');
        $this->assertSame(0, $none['today']['count']);
        $this->assertNull($none['since_launch']['count'], 'no first lead, no start, no figure');
        $this->assertNull($none['since_launch']['href']);
    }

    public function test_an_id_that_is_another_companys_is_never_echoed_into_a_link(): void
    {
        $a = $this->provisionTenant('Periods Echo A');
        $b = $this->provisionTenant('Periods Echo B');
        $project = $this->asTenant($b['tenant'], fn () => Project::create(['name' => 'مشروع ب']));
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'ب', 'phone_normalized' => '+966500099001', 'status' => 'new', 'platform' => 'meta', 'campaign_id' => 'b-campaign-777', 'ad_id' => 'b-ad-888']));

        foreach (['campaign_id=b-campaign-777', 'ad_id=b-ad-888', 'project_id='.$project->uuid] as $query) {
            $res = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/periods?'.$query)->assertOk();
            $body = $res->getContent();

            $this->assertStringNotContainsString('b-campaign-777', $body);
            $this->assertStringNotContainsString('b-ad-888', $body);
            $this->assertStringNotContainsString($project->uuid, $body);

            foreach ($res->json('data.periods') as $period) {
                $this->assertSame(0, $period['count']);
                $this->assertNull($period['href']);
            }
        }
    }
}
