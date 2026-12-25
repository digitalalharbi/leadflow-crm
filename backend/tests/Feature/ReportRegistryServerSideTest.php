<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The report settings registry is enforced where the data is built, for every component at once: a link with the cost
 * and revenue sections off carries no money figure in ANY other section, and a figure the owner did not choose is not
 * in the payload. Another workspace's link never carries this workspace's campaigns.
 */
class ReportRegistryServerSideTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Registry A');
        $this->b = $this->provisionTenant('Registry B');
    }

    private function seedWork(array $t, string $name): void
    {
        $this->asTenant($t['tenant'], function () use ($name) {
            $campaign = Campaign::create(['platform' => 'meta', 'name' => $name, 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $campaign->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 500_000, 'currency' => 'SAR']);

            foreach (range(1, 4) as $i) {
                $lead = Lead::create(['full_name' => "ع{$i}", 'phone_normalized' => '+9665510'.self::uniqueDigits(5), 'status' => 'won']);
                DB::table('leads')->where('id', $lead->id)->update(['deal_value_minor' => 100_000, 'campaign_ref_id' => $campaign->id, 'created_at' => now()->subDay()]);
            }
        });
    }

    private function link(array $t, array $on): array
    {
        $layout = array_map(fn (string $key) => ['key' => $key, 'on' => in_array($key, $on, true)], ReportTemplates::SECTIONS);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'سجل', 'template' => 'executive', 'layout' => $layout])->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    public function test_with_cost_and_revenue_off_no_section_carries_a_money_figure(): void
    {
        $this->seedWork($this->a, 'حملة أ');
        $money = collect(ReportTemplates::components())->flatMap(fn (array $c) => $c['money_metrics'])->unique()->values()->all();
        $this->assertNotEmpty($money);

        $open = array_values(array_diff(ReportTemplates::SECTIONS, ReportTemplates::MONEY, ['exec_tracking']));
        $data = $this->link($this->a, $open);
        $text = json_encode($data);

        foreach (['spend', 'revenue', 'cpl', 'cac', 'roas', 'cpql', 'avg_deal', 'cost_per_opportunity'] as $key) {
            // A figure is a key with a value; the name of a definition in a list is only a name.
            $this->assertStringNotContainsString('"'.$key.'":', $text, "the figure {$key} leaked into a link whose money sections are off");
        }
    }

    public function test_a_figure_the_owner_did_not_choose_is_not_in_the_payload(): void
    {
        $this->seedWork($this->a, 'حملة أ');
        $layout = [['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads']]]];
        $share = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', ['name' => 'سجل', 'template' => 'executive', 'layout' => $layout])->assertCreated()->json('data.share');
        $data = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');

        $this->assertArrayHasKey('leads', $data['kpis']);
        foreach (['interested', 'visits', 'reservations', 'won'] as $key) {
            $this->assertArrayNotHasKey($key, $data['kpis']);
        }
    }

    public function test_company_b_link_never_carries_company_a_campaigns(): void
    {
        $this->seedWork($this->a, 'حملة سرية للشركة أ');
        $this->seedWork($this->b, 'حملة الشركة ب');

        $data = $this->link($this->b, ['kpi_volume', 'platforms', 'campaigns']);
        $text = json_encode($data, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('حملة سرية للشركة أ', $text);
    }
}
