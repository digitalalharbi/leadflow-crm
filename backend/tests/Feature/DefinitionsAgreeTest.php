<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\Campaign;
use App\Models\Creative;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One word, one definition. A creative's "qualified" is the funnel's "qualified" (reached it or anything past it,
 * interest included), and the report's "needs a person" is the same rule as the list the Leads screen opens.
 * Isolation: another workspace's leads appear in neither figure.
 */
class DefinitionsAgreeTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Defs A');
        $this->b = $this->provisionTenant('Defs B');
    }

    public function test_a_creatives_qualified_count_follows_the_funnel_rule_including_interest(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            $campaign = Campaign::create(['platform' => 'meta', 'external_id' => 'c1', 'name' => 'حملة', 'origin' => 'sync']);
            $creative = Creative::create(['platform' => 'meta', 'external_id' => 'cr1', 'format' => 'video', 'headline' => 'ع']);
            $ad = Ad::create(['campaign_id' => $campaign->id, 'creative_id' => $creative->id, 'external_id' => 'a1', 'name' => 'إعلان', 'status' => 'active']);
            MetricSnapshot::create(['campaign_id' => $campaign->id, 'ad_id' => $ad->id, 'platform' => 'meta', 'level' => 'ad', 'date' => now()->toDateString(), 'spend_minor' => 30000, 'impressions' => 2000, 'clicks' => 40]);

            foreach (['new' => 'cold', 'contacted' => 'interested', 'qualified' => 'cold'] as $status => $interest) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665009'.self::uniqueDigits(5), 'status' => $status]);
                DB::table('leads')->where('id', $lead->id)->update(['ad_ref_id' => $ad->id, 'campaign_ref_id' => $campaign->id, 'interest_level' => $interest]);
            }
        });

        $row = $this->actingAs($this->a['admin'])->getJson('/api/v1/creatives')->assertOk()->json('data.creatives.0');

        $this->assertSame(3, $row['leads']);
        $this->assertSame(2, $row['qualified'], 'the interested lead counts as qualified, as it does in the funnel');
    }

    public function test_the_report_needs_a_person_figure_equals_the_list_and_ignores_a_stale_reason(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            $stale = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665011'.self::uniqueDigits(5), 'status' => 'new']);
            DB::table('leads')->where('id', $stale->id)->update(['needs_human_reason' => 'old', 'automation_state' => 'running']);
            $open = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665012'.self::uniqueDigits(5), 'status' => 'new']);
            DB::table('leads')->where('id', $open->id)->update(['needs_human_reason' => 'asked', 'automation_state' => 'handed_off', 'handed_off_at' => now()->subHour()]);
        });
        $this->asTenant($this->b['tenant'], function () {
            $other = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665013'.self::uniqueDigits(5), 'status' => 'new']);
            DB::table('leads')->where('id', $other->id)->update(['needs_human_reason' => 'asked', 'automation_state' => 'handed_off', 'handed_off_at' => now()->subHour()]);
        });

        $share = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', ['name' => 'أتمتة', 'template' => 'executive', 'layout' => [['key' => 'automation', 'on' => true]]])->assertCreated()->json('data.share');
        $shown = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.automation.needs_human');
        $list = (int) $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?per_page=100&view=needs_human')->assertOk()->json('meta.total');

        $this->assertSame(1, $list);
        $this->assertSame($list, $shown);
    }
}
