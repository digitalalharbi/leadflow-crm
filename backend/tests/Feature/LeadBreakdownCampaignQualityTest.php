<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadBreakdown;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The campaign as a fixed dimension, crossed with lead quality: every cell is the length of the list its link opens, another
 * workspace's campaign of the same name is in none of it, and a reader outside the workspace never sees a group under the threshold.
 */
class LeadBreakdownCampaignQualityTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, string $campaign, string $quality, int $count): void
    {
        $this->asTenant($t['tenant'], function () use ($campaign, $quality, $count) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665542'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay(), 'campaign_name' => $campaign, 'qualification_status' => $quality]);
            }
        });
    }

    public function test_campaign_by_quality_is_the_list_it_opens_and_hides_small_groups_outside(): void
    {
        $a = $this->provisionTenant('Camp A');
        $b = $this->provisionTenant('Camp B');
        $this->seedLeads($a, 'حملة الصيف', 'qualified', 6);
        $this->seedLeads($a, 'حملة الصيف', 'not_qualified', 5);
        $this->seedLeads($a, 'حملة صغيرة', 'qualified', 2);
        $this->seedLeads($b, 'حملة الصيف', 'qualified', 30);

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=campaign_name&by=qualification_status')->assertOk()->json('data');
        $this->assertSame(13, $data['total'], "workspace B's same-named campaign is not counted");

        foreach ($data['cells'] as $c) {
            $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$c['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($c['count'], $list, "{$c['row']} x {$c['col']}");
        }

        $this->asTenant($a['tenant'], function () use ($a) {
            $out = app(LeadBreakdown::class)->cross(Request::create('/x'), $a['admin'], 'campaign_name', 'qualification_status', LeadBreakdown::HIDE_BELOW);
            $this->assertSame(['حملة الصيف'], $out['rows']);
            $this->assertNull($out['outside'], 'the 2 left over are withheld');
            $this->assertSame(11, array_sum(array_column($out['cells'], 'count')));
        });
    }
}
