<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadFunnel;
use App\Models\CampaignSpend;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The analytics screen's platform, campaign, source and loss-reason boards run on the code a live report runs on
 * (`GET /reports/boards`), and the grouped reports count through the funnel's own conditions.
 */
class ReportBoardsEndpointTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Boards');
        $this->b = $this->provisionTenant('Beta Boards');

        $this->asTenant($this->a['tenant'], function () {
            foreach ([['meta', 'new'], ['meta', 'qualified'], ['meta', 'won'], ['tiktok', 'contacted']] as [$platform, $status]) {
                $lead = Lead::create(['full_name' => 'Lead', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => $status, 'platform' => $platform]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
        $this->asTenant($this->b['tenant'], function () {
            foreach (range(1, 3) as $i) {
                $lead = Lead::create(['full_name' => 'Other', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'status' => 'won', 'platform' => 'snapchat']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
        });
    }

    private function boards(array $as, array $query = [])
    {
        return $this->actingAs($as['admin'])->getJson('/api/v1/reports/boards?'.http_build_query($query + ['sections' => ['platforms', 'sources', 'loss_reasons'], 'days' => 30]));
    }

    public function test_conclusions_come_from_the_workspace_own_findings_only(): void
    {
        $data = $this->boards($this->a, ['sections' => ['insights', 'recommendations']])->assertOk()->json('data');

        $this->assertIsArray($data['insights']);
        $this->assertIsArray($data['recommendations']);
        $this->assertSame([], $data['withheld']);
        $this->assertStringNotContainsString('snapchat', json_encode($data), 'company B has only snapchat leads');
    }

    public function test_the_platform_board_counts_by_the_funnels_own_steps(): void
    {
        $platforms = collect($this->boards($this->a)->assertOk()->json('data.platforms'))->keyBy('key');

        $this->assertSame(3, $platforms['meta']['leads']);
        $this->assertSame(2, $platforms['meta']['qualified'], 'a qualified and a won lead both reached "qualified"');
        $this->assertSame(1, $platforms['meta']['won']);
        $this->assertSame(1, $platforms['tiktok']['leads']);

        // The same number the funnel itself gives for the same leads.
        $this->asTenant($this->a['tenant'], function () use ($platforms) {
            $steps = LeadFunnel::counts(Lead::query()->where('leads.platform', 'meta'))['steps'];
            $this->assertSame($steps['qualified'], $platforms['meta']['qualified']);
        });
    }

    public function test_the_sources_board_and_the_platform_board_agree_on_qualified(): void
    {
        $data = $this->boards($this->a)->assertOk()->json('data');
        $sources = collect($data['sources'])->pluck('qualified', 'platform');
        $platforms = collect($data['platforms'])->pluck('qualified', 'key');

        $this->assertSame($platforms['meta'], $sources['meta']);
    }

    public function test_the_grouped_report_uses_the_funnel_and_an_absent_rate_is_null_not_zero(): void
    {
        $rows = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/reports?type=platform')->assertOk()->json('data.rows'))->keyBy('key');
        $this->assertSame(2, $rows['meta']['qualified']);
        $this->assertEquals(33.3, $rows['meta']['conversion_rate']);

        // A workspace with no leads in the period has no rate, which is not a rate of 0%.
        $empty = $this->actingAs($this->a['admin'])->getJson('/api/v1/reports?type=platform&date_from=2000-01-01&date_to=2000-01-02')->assertOk()->json('data');
        $this->assertSame([], $empty['rows']);
        $this->assertNull($empty['totals']['conversion_rate']);

        $perf = $this->actingAs($this->a['admin'])->getJson('/api/v1/reports/performance?date_from=2000-01-01&date_to=2000-01-02')->assertOk()->json('data');
        $this->assertNull($perf['rates']['win_rate']);
    }

    public function test_another_workspace_never_appears_and_its_ids_are_not_found(): void
    {
        $data = $this->boards($this->a)->assertOk()->json('data');
        $this->assertNotContains('snapchat', array_column($data['platforms'], 'key'));
        $this->assertNotContains('snapchat', array_column($data['sources'], 'platform'));

        $bData = $this->boards($this->b)->assertOk()->json('data');
        $this->assertSame(['snapchat'], array_column($bData['platforms'], 'key'));

        // A person from the other workspace named as owner resolves to nothing here.
        $this->boards($this->a, ['assigned_to' => $this->b['admin']->uuid])->assertNotFound();
    }

    public function test_no_money_is_built_for_one_persons_leads_or_without_the_permission(): void
    {
        $alone = $this->boards($this->a, ['assigned_to' => $this->a['admin']->uuid])->assertOk()->json('data');
        $this->assertNotContains('kpi_cost', $alone['sections']);
        $this->assertNotContains('kpi_revenue', $alone['sections']);
        foreach ($alone['platforms'] as $row) {
            $this->assertArrayNotHasKey('spend', $row);
            $this->assertArrayNotHasKey('revenue', $row);
        }

        $this->getJson('/api/v1/reports/boards')->assertUnprocessable();
    }

    public function test_a_campaign_that_exists_only_as_a_name_on_leads_is_on_the_board_with_its_typed_spend(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            foreach (['qualified', 'new'] as $status) {
                $lead = Lead::create(['full_name' => 'Named', 'phone_normalized' => '+9665514'.self::uniqueDigits(5), 'status' => $status, 'platform' => 'meta', 'campaign_name' => 'حملة بالاسم فقط']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()]);
            }
            CampaignSpend::create(['platform' => 'meta', 'campaign_name' => 'حملة بالاسم فقط', 'spend_date' => now()->subDay()->toDateString(), 'amount_minor' => 20_000, 'currency' => 'SAR', 'source' => 'manual']);
        });

        $row = collect($this->boards($this->a, ['sections' => ['campaigns']])->assertOk()->json('data.campaigns'))->firstWhere('name', 'حملة بالاسم فقط');

        $this->assertSame(2, $row['leads']);
        $this->assertSame(1, $row['qualified']);
        $this->assertEquals(200.0, $row['spend']);
        $this->assertEquals(100.0, $row['cpl']);
        $this->assertNull($row['cac'], 'nothing was won, so there is no cost per sale — not zero');

        // Another workspace's board never carries it.
        $names = array_column($this->boards($this->b, ['sections' => ['campaigns']])->assertOk()->json('data.campaigns'), 'name');
        $this->assertNotContains('حملة بالاسم فقط', $names);
    }
}
