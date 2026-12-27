<?php

namespace Tests\Feature;

use App\Domain\Analytics\KpiRegistry;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The non-money ad figures a client may read (leads received, qualified) come from AdKpis on the inside and from the shared report's
 * campaign rows on the outside. Per campaign they are the same number, and the same as the length of the leads list for that campaign.
 * Another workspace's campaign of the same name is in none of them.
 */
class ExternalAdFiguresEqualInternalEqualListTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function campaign(array $t, string $ext, array $statuses): Campaign
    {
        return $this->asTenant($t['tenant'], function () use ($ext, $statuses) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => $ext, 'name' => 'حملة '.$ext, 'origin' => Campaign::ORIGIN_SYNC, 'status' => 'active']);

            foreach ($statuses as $status) {
                $this->n++;
                $lead = Lead::create(['full_name' => 'ع '.$this->n, 'phone_normalized' => '+9665'.str_pad((string) (47000000 + $this->n), 8, '0', STR_PAD_LEFT), 'status' => $status, 'platform' => 'meta', 'campaign_id' => $ext, 'campaign_ref_id' => $c->id]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay(), 'first_contact_at' => $status === 'new' ? null : now()->subDay()]);
            }

            return $c;
        });
    }

    public function test_leads_and_qualified_per_campaign_are_the_same_outside_inside_and_in_the_list(): void
    {
        $a = $this->provisionTenant('Ads A');
        $b = $this->provisionTenant('Ads B');
        $one = $this->campaign($a, 'c1', ['new', 'new', 'qualified', 'won', 'won']);
        $two = $this->campaign($a, 'c2', ['new', 'qualified']);
        $this->campaign($b, 'c1', ['won', 'won', 'won', 'won', 'qualified']);

        foreach (['ad_leads', 'ad_qualified'] as $key) {
            $this->assertTrue(KpiRegistry::EXTERNAL_SAFE[$key], "{$key} is offered outside");
        }

        $from = now()->subDays(7)->toDateString();
        $to = now()->toDateString();
        $inside = collect($this->actingAs($a['admin'])->getJson("/api/v1/ad-kpis?level=campaign&from={$from}&to={$to}")->assertOk()->json('data.rows'))->keyBy('external_id');

        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'تكافؤ', 'template' => 'executive', 'layout' => [['key' => 'campaigns', 'on' => true]], 'days' => 7])->assertCreated()->json('data.share');
        $outside = collect($this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.campaigns'))->keyBy('name');

        foreach ([['c1', $one, 5, 3], ['c2', $two, 2, 1]] as [$ext, $campaign, $leads, $qualified]) {
            $list = fn (string $extra) => $this->actingAs($a['admin'])->getJson("/api/v1/leads?campaign_ref[]={$campaign->uuid}&date_from={$from}{$extra}&per_page=100")->assertOk()->json('meta.total');

            $this->assertSame($leads, $inside[$ext]['kpis']['leads']['value'], "{$ext}: inside leads");
            $this->assertSame($leads, $outside['حملة '.$ext]['leads'], "{$ext}: outside leads");
            $this->assertSame($leads, $list(''), "{$ext}: list");
            $this->assertSame($qualified, $inside[$ext]['kpis']['qualified']['value'], "{$ext}: inside qualified");
            $this->assertSame($qualified, $outside['حملة '.$ext]['qualified'], "{$ext}: outside qualified");
            $this->assertSame($qualified, $list('&funnel=qualified'), "{$ext}: qualified list");
        }
    }
}
