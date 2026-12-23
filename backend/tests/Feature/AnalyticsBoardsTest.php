<?php

namespace Tests\Feature;

use App\Domain\Access\AccessResolver;
use App\Domain\Analytics\LeadFunnel;
use App\Domain\Reports\ReportTemplates;
use App\Enums\Role;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\PermissionRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The "quality" and "marketing and sales" sections: one builder for the analytics screen, a live link and a saved report,
 * counted through the funnel's own conditions, with money held back on the server and a dash (null) wherever nothing was
 * measured.
 *
 * Tenant isolation: `test_another_workspace_never_appears_in_either_section` proves a workspace reads only its own leads,
 * campaigns and spend through these sections.
 */
class AnalyticsBoardsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Quality');
        $this->b = $this->provisionTenant('Beta Quality');

        $this->asTenant($this->a['tenant'], function () {
            $meta = Campaign::create(['platform' => 'meta', 'name' => 'حملة ميتا', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $meta->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 100_000, 'currency' => 'SAR']);

            foreach ([['meta', 'new'], ['meta', 'qualified'], ['meta', 'won'], ['tiktok', 'contacted'], ['website', 'new']] as $i => [$platform, $status]) {
                $lead = Lead::create(['full_name' => 'Lead', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => $status, 'platform' => $platform, 'deal_value_minor' => $status === 'won' ? 50_000 : null]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay()] + ($platform === 'meta' ? ['campaign_ref_id' => $meta->id] : []));
            }
        });
        $this->asTenant($this->b['tenant'], function () {
            $other = Campaign::create(['platform' => 'snapchat', 'name' => 'حملة أخرى', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'snapchat', 'level' => 'campaign', 'campaign_id' => $other->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 900_000, 'currency' => 'SAR']);
            foreach (range(1, 3) as $i) {
                $lead = Lead::create(['full_name' => 'Other', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'status' => 'won', 'platform' => 'snapchat', 'deal_value_minor' => 90_000]);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDay(), 'campaign_ref_id' => $other->id]);
            }
        });
    }

    private function boards(array $as, array $query = [])
    {
        return $this->actingAs($as['admin'])->getJson('/api/v1/reports/boards?'.http_build_query($query + ['sections' => ['quality', 'marketing_sales'], 'days' => 30]));
    }

    public function test_quality_counts_by_the_funnels_own_steps_and_a_card_equals_its_list(): void
    {
        $data = $this->boards($this->a)->assertOk()->json('data.quality');
        $rows = collect($data['rows'])->keyBy('key');

        $this->assertSame('source', $data['level']);
        $this->assertSame(3, $rows['meta']['leads']);
        $this->assertSame(2, $rows['meta']['qualified']);
        $this->assertSame(1, $rows['meta']['won']);
        $this->assertSame(5, $data['totals']['leads']);

        $this->asTenant($this->a['tenant'], function () use ($rows, $data) {
            $steps = LeadFunnel::counts(Lead::query()->where('leads.platform', 'meta'))['steps'];
            $this->assertSame($steps['qualified'], $rows['meta']['qualified']);
            $this->assertSame($steps['won'], $rows['meta']['won']);
            // The number on the card is the length of the list it opens.
            $this->assertSame($rows['meta']['leads'], Lead::query()->where('leads.platform', 'meta')->count());
            $this->assertSame($data['totals']['leads'], Lead::query()->count());
        });
    }

    public function test_a_rate_comes_from_its_own_base_and_an_absent_value_is_null_never_zero(): void
    {
        $data = $this->boards($this->a, ['sections' => ['quality']])->assertOk()->json('data.quality');
        $rows = collect($data['rows'])->keyBy('key');

        $this->assertEquals(66.7, $rows['meta']['qualified_rate']);
        // No spend was ever recorded for tiktok or the website: no cost, not a cost of zero.
        $this->assertNull($rows['tiktok']['spend']);
        $this->assertNull($rows['tiktok']['cpl']);
        $this->assertNull($rows['tiktok']['roas']);
        // Nobody won on tiktok, so there is no return to speak of either.
        $this->assertSame(0, $rows['tiktok']['won']);

        // A period with nothing in it has no rows and no totals to invent a rate from.
        $empty = $this->boards($this->a, ['sections' => ['quality'], 'date_from' => '2000-01-01', 'date_to' => '2000-01-02'])->assertOk()->json('data.quality');
        $this->assertSame([], $empty['rows']);
        $this->assertNull($empty['totals']['qualified_rate']);
        $this->assertNull($empty['totals']['spend']);
        $this->assertNull($empty['totals']['cpl']);
    }

    public function test_marketing_and_sales_carry_the_campaign_basis_and_the_source_basis_apart(): void
    {
        $data = $this->boards($this->a, ['sections' => ['marketing_sales']])->assertOk()->json('data.marketing_sales');

        $this->assertTrue($data['basis']['campaign_basis_available']);
        $this->assertSame('platform', $data['group']);
        $this->assertSame(['meta'], array_column($data['rows'], 'key'));
        $this->assertEquals(1000.0, $data['totals']['spend']);
        $this->assertEquals(333.33, $data['totals']['cpl']);
        $this->assertSame(3, $data['totals']['leads']);
        // Every lead by its own platform, even those no campaign claims.
        $this->assertEqualsCanonicalizing(['meta', 'tiktok', 'website'], array_column($data['sources']['rows'], 'source'));
        $this->assertSame(5, $data['sources']['totals']['leads']);
    }

    public function test_a_period_compared_carries_the_one_before_as_raw_totals(): void
    {
        $data = $this->boards($this->a, ['compare' => 1, 'sections' => ['quality', 'marketing_sales']])->assertOk()->json('data');

        $this->assertSame(0, $data['quality']['previous_totals']['leads']);
        $this->assertNull($data['quality']['previous_totals']['cpl']);
        $this->assertSame(0, $data['marketing_sales']['previous_totals']['leads']);
        $this->assertNull($data['marketing_sales']['previous_totals']['spend']);

        $without = $this->boards($this->a)->assertOk()->json('data');
        $this->assertNull($without['quality']['previous_totals']);
    }

    public function test_filters_narrow_both_sections_on_the_server(): void
    {
        $quality = $this->boards($this->a, ['platform' => ['tiktok'], 'sections' => ['quality']])->assertOk()->json('data.quality');
        $this->assertSame(['tiktok'], array_column($quality['rows'], 'key'));
        $this->assertSame(1, $quality['totals']['leads']);

        $marketing = $this->boards($this->a, ['platform' => ['tiktok'], 'sections' => ['marketing_sales']])->assertOk()->json('data.marketing_sales');
        $this->assertSame([], $marketing['rows']);
        $this->assertFalse($marketing['basis']['campaign_basis_available']);
        $this->assertSame(['tiktok'], array_column($marketing['sources']['rows'], 'source'));
    }

    public function test_one_persons_leads_carry_no_spend_and_no_campaign_basis(): void
    {
        $data = $this->boards($this->a, ['assigned_to' => $this->a['admin']->uuid])->assertOk()->json('data');

        $this->assertNotContains('kpi_cost', $data['sections']);
        $this->assertArrayNotHasKey('spend', $data['quality']['totals']);
        $this->assertArrayNotHasKey('cpl', $data['quality']['totals']);
        $this->assertArrayNotHasKey('revenue', $data['quality']['totals']);
        $this->assertTrue($data['marketing_sales']['basis']['by_person']);
        $this->assertSame([], $data['marketing_sales']['rows']);
        $this->assertNull($data['marketing_sales']['totals']);
    }

    public function test_money_leaves_with_the_permission_not_with_the_page(): void
    {
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);
        foreach (['spend.view', 'revenue.view'] as $permission) {
            $this->asTenant($this->a['tenant'], fn () => PermissionRule::create(['layer' => 'role', 'role_key' => 'manager', 'permission' => $permission, 'effect' => 'deny']));
        }
        AccessResolver::flush();

        $json = $this->actingAs($manager->fresh())->getJson('/api/v1/reports/boards?'.http_build_query(['sections' => ['quality', 'marketing_sales'], 'days' => 30, 'compare' => 1]))->assertOk()->json('data');

        foreach (['quality', 'marketing_sales'] as $section) {
            foreach (['totals', 'previous_totals'] as $block) {
                foreach (['spend', 'cpl', 'cpql', 'cac', 'roas', 'revenue', 'cost_per_stage'] as $money) {
                    $this->assertArrayNotHasKey($money, $json[$section][$block] ?? [], "{$section}.{$block}.{$money} must not be sent without spend.view and revenue.view");
                }
            }
            foreach ($json[$section]['rows'] as $row) {
                $this->assertArrayNotHasKey('spend', $row);
                $this->assertArrayNotHasKey('revenue', $row);
            }
        }
        $this->assertArrayNotHasKey('revenue', $json['marketing_sales']['sources']['totals']);
        // The counts are still there: only the money was held back.
        $this->assertSame(5, $json['quality']['totals']['leads']);
    }

    public function test_the_levels_of_the_chain_are_chosen_on_the_server(): void
    {
        $data = $this->boards($this->a, ['sections' => ['quality'], 'level' => 'campaign'])->assertOk()->json('data.quality');
        $this->assertSame('campaign', $data['level']);
        $this->assertSame(['حملة ميتا'], array_column($data['rows'], 'label'));
        $this->assertEquals(1000.0, $data['rows'][0]['spend']);

        $this->boards($this->a, ['sections' => ['quality'], 'level' => 'nonsense'])->assertUnprocessable();
    }

    public function test_another_workspace_never_appears_in_either_section(): void
    {
        $a = $this->boards($this->a)->assertOk()->json('data');
        $this->assertNotContains('snapchat', array_column($a['quality']['rows'], 'key'));
        $this->assertNotContains('snapchat', array_column($a['marketing_sales']['rows'], 'key'));
        $this->assertNotContains('snapchat', array_column($a['marketing_sales']['sources']['rows'], 'source'));
        $this->assertEquals(1000.0, $a['marketing_sales']['totals']['spend'], 'the other workspace spent 9000 and none of it is here');

        $b = $this->boards($this->b)->assertOk()->json('data');
        $this->assertSame(['snapchat'], array_column($b['quality']['rows'], 'key'));
        $this->assertSame(3, $b['quality']['totals']['leads']);
        $this->assertNotContains('meta', array_column($b['marketing_sales']['sources']['rows'], 'source'));
    }

    public function test_a_live_report_carries_both_sections_and_the_server_withholds_money_until_the_cost_section_is_on(): void
    {
        $make = fn (array $sections) => $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', ['name' => 'جودة', 'template' => 'client', 'sections' => $sections])->assertCreated()->json('data.share');

        $plain = $make(['quality' => true, 'marketing_sales' => true]);
        $data = $this->getJson('/api/v1/shared/reports/'.basename($plain['url']))->assertOk()->json('data');
        $this->assertSame(5, $data['quality']['totals']['leads']);
        $this->assertSame(['meta'], array_column($data['marketing_sales']['rows'], 'key'));
        $json = json_encode($data);
        foreach (['"spend"', '"cpl"', '"revenue"', '"roas"'] as $money) {
            $this->assertStringNotContainsString($money, $json, "{$money} must not be in a report without the cost and revenue sections");
        }

        $costed = $make(['quality' => true, 'marketing_sales' => true, 'kpi_cost' => true]);
        $with = $this->getJson('/api/v1/shared/reports/'.basename($costed['url']))->assertOk()->json('data');
        $this->assertEquals(1000.0, $with['quality']['totals']['spend']);
        $this->assertEquals(1000.0, $with['marketing_sales']['totals']['spend']);
        $this->assertSame($with['kpis']['cpl'], $with['quality']['totals']['cpl'] === null ? null : $with['kpis']['cpl']);

        // A report chosen to carry only some figures sends only those.
        $narrow = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-shares', [
            'name' => 'ضيق', 'template' => 'client', 'sections' => ['quality' => true, 'kpi_cost' => true],
            'layout' => [['key' => 'quality', 'on' => true, 'visible_to' => 'public', 'days' => null, 'options' => ['metrics' => ['leads', 'qualified']]], ['key' => 'kpi_cost', 'on' => true, 'visible_to' => 'public', 'days' => null]],
        ])->assertCreated()->json('data.share');
        $only = $this->getJson('/api/v1/shared/reports/'.basename($narrow['url']))->assertOk()->json('data.quality.totals');
        $this->assertEqualsCanonicalizing(['leads', 'qualified'], array_keys($only));

        // The saved copy is the live one frozen: a lead that arrives afterwards is not in it.
        $snapshot = $this->actingAs($this->a['admin'])->postJson("/api/v1/report-shares/{$narrow['id']}/snapshot")->assertCreated()->json('data.share');
        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'Late', 'phone_normalized' => '+9665515'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']));
        $frozen = $this->getJson('/api/v1/shared/reports/'.basename($snapshot['url']))->assertOk()->json('data.quality.totals');
        $this->assertSame($only['leads'], $frozen['leads']);
    }

    public function test_the_two_sections_are_in_the_report_registry_with_their_choosable_figures(): void
    {
        $components = ReportTemplates::components();

        foreach (['quality', 'marketing_sales'] as $key) {
            $this->assertArrayHasKey($key, $components);
            $this->assertContains('spend', $components[$key]['money_metrics']);
            $this->assertContains('qualified', $components[$key]['metrics']);
        }
        $this->assertContains('quality', ReportTemplates::NOT_FOR_PARTNERS);
        $this->assertContains('marketing_sales', ReportTemplates::NOT_FOR_PARTNERS);
    }
}
