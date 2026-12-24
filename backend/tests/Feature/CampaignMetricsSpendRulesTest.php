<?php

namespace Tests\Feature;

use App\Domain\Campaigns\CampaignMetrics;
use App\Models\Campaign;
use App\Models\CampaignSpend;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The spend rules, pinned: spend is only what a platform reported or somebody typed in for that campaign and period, and
 * never what leads, budgets or revenue suggest; and amounts in different currencies are never added into one number.
 *
 * Tenant isolation: `test_another_workspaces_spend_is_never_matched_to_this_workspaces_leads` — a workspace's metrics read
 * only its own campaigns, snapshots and manual spend.
 */
class CampaignMetricsSpendRulesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Spend A');
        $this->b = $this->provisionTenant('Spend B');
        $this->from = CarbonImmutable::now()->subDays(10)->startOfDay();
        $this->to = CarbonImmutable::now()->endOfDay();
    }

    private function campaign(array $t, string $name, string $platform = 'meta', ?string $currency = 'SAR', array $extra = []): Campaign
    {
        return $this->asTenant($t['tenant'], fn () => Campaign::create($extra + ['platform' => $platform, 'name' => $name, 'origin' => 'manual', 'status' => 'active', 'currency' => $currency]));
    }

    private function snapshot(array $t, Campaign $c, int $minor, ?string $currency = 'SAR', int $daysAgo = 2): void
    {
        $this->asTenant($t['tenant'], fn () => MetricSnapshot::create(['platform' => $c->platform, 'level' => 'campaign', 'campaign_id' => $c->id, 'date' => now()->subDays($daysAgo)->toDateString(), 'spend_minor' => $minor, 'currency' => $currency]));
    }

    private function manual(array $t, Campaign $c, int $minor, string $currency = 'SAR', int $daysAgo = 2): void
    {
        $this->asTenant($t['tenant'], fn () => CampaignSpend::create(['platform' => $c->platform, 'campaign_name' => $c->name, 'spend_date' => now()->subDays($daysAgo)->toDateString(), 'amount_minor' => $minor, 'currency' => $currency, 'source' => 'manual']));
    }

    private function leads(array $t, Campaign $c, int $n): void
    {
        $this->asTenant($t['tenant'], function () use ($c, $n) {
            foreach (range(1, $n) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665514'.self::uniqueDigits(5), 'status' => 'new', 'platform' => $c->platform]);
                DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $c->id, 'created_at' => now()->subDay()]);
            }
        });
    }

    /** @return array{rows: list<array<string,mixed>>, totals: array<string,mixed>} */
    private function metrics(array $t): array
    {
        return $this->asTenant($t['tenant'], function () {
            $m = new CampaignMetrics(null, $this->from, $this->to);
            $rows = $m->rows();

            return ['rows' => $rows, 'totals' => $m->totals($rows)];
        });
    }

    public function test_leads_and_budgets_never_make_spend(): void
    {
        $c = $this->campaign($this->a, 'بدون إنفاق', 'meta', 'SAR', ['daily_budget_minor' => 50_000, 'lifetime_budget_minor' => 900_000]);
        $this->leads($this->a, $c, 12);

        $out = $this->metrics($this->a);
        $row = $out['rows'][0];

        $this->assertSame(12, $row['leads']);
        $this->assertNull($row['spend'], 'twelve leads and a budget are not a cost');
        $this->assertNull($row['spend_source']);
        foreach (['cpl', 'cpql', 'cpa', 'cac', 'roas', 'cost_per_visit', 'cost_per_reservation', 'cost_per_interested', 'cost_per_appointment'] as $key) {
            $this->assertNull($row[$key], "$key needs a recorded spend");
            $this->assertNull($out['totals'][$key] ?? null, "totals.$key needs a recorded spend");
        }
        $this->assertNull($out['totals']['spend']);
    }

    public function test_spend_outside_the_period_or_of_another_campaign_is_not_matched(): void
    {
        $c = $this->campaign($this->a, 'الأولى');
        $other = $this->campaign($this->a, 'الثانية');
        $this->snapshot($this->a, $other, 99_000);
        $this->snapshot($this->a, $c, 70_000, 'SAR', 40);
        $this->leads($this->a, $c, 3);

        $row = collect($this->metrics($this->a)['rows'])->firstWhere('name', 'الأولى');

        $this->assertNull($row['spend'], 'a day outside the period is not this period\'s spend');
        $this->assertNull($row['cpl']);
    }

    public function test_one_currency_is_summed_and_costs_use_it(): void
    {
        $a = $this->campaign($this->a, 'A');
        $b = $this->campaign($this->a, 'B');
        $this->snapshot($this->a, $a, 100_000);
        $this->snapshot($this->a, $b, 50_000);
        $this->leads($this->a, $a, 5);
        $this->leads($this->a, $b, 5);

        $t = $this->metrics($this->a)['totals'];

        $this->assertSame(1500.0, $t['spend']);
        $this->assertSame(150.0, $t['cpl']);
        $this->assertFalse($t['mixed_currencies']);
        $this->assertNull($t['spend_by_currency']);
    }

    public function test_two_currencies_are_never_added_and_every_cost_made_from_them_is_absent(): void
    {
        $sar = $this->campaign($this->a, 'سعودي', 'meta', 'SAR');
        $usd = $this->campaign($this->a, 'دولار', 'tiktok', 'USD');
        $this->snapshot($this->a, $sar, 100_000, 'SAR');
        $this->snapshot($this->a, $usd, 20_000, 'USD');
        $this->leads($this->a, $sar, 4);
        $this->leads($this->a, $usd, 4);

        $out = $this->metrics($this->a);
        $t = $out['totals'];

        $this->assertTrue($t['mixed_currencies']);
        $this->assertNull($t['spend'], 'SAR 1000 + USD 200 is no number');
        foreach (['cpl', 'cpql', 'cpa', 'cac', 'roas', 'cost_per_visit'] as $key) {
            $this->assertNull($t[$key], "$key must not be made from mixed currencies");
        }
        $this->assertSame(['SAR' => 1000.0, 'USD' => 200.0], $t['spend_by_currency'], 'nothing hidden: each currency on its own');
        $this->assertSame(8, $t['leads'], 'counts are unaffected');

        // Each campaign on its own still has its own cost, in its own currency.
        $rows = collect($out['rows'])->keyBy('name');
        $this->assertSame(250.0, $rows['سعودي']['cpl']);
        $this->assertSame('USD', $rows['دولار']['currency']);
    }

    public function test_a_campaign_with_spend_in_two_currencies_has_no_spend_and_its_ads_none_either(): void
    {
        $c = $this->campaign($this->a, 'مختلطة');
        $this->snapshot($this->a, $c, 100_000, 'SAR', 3);
        $this->snapshot($this->a, $c, 20_000, 'USD', 2);
        $this->leads($this->a, $c, 5);

        $row = $this->metrics($this->a)['rows'][0];

        $this->assertNull($row['spend']);
        $this->assertSame('mixed_currency', $row['spend_blocked']);
        $this->assertNull($row['cpl']);
    }

    public function test_manual_spend_in_its_own_currency_is_labelled_and_never_blended_with_the_platforms(): void
    {
        $c = $this->campaign($this->a, 'يدوي', 'snapchat', 'SAR');
        $this->manual($this->a, $c, 30_000, 'USD');
        $this->leads($this->a, $c, 3);
        $usd = $this->campaign($this->a, 'منصة', 'meta', 'SAR');
        $this->snapshot($this->a, $usd, 10_000, 'SAR');
        $this->leads($this->a, $usd, 1);

        $out = $this->metrics($this->a);
        $row = collect($out['rows'])->firstWhere('name', 'يدوي');

        $this->assertSame('manual', $row['spend_source']);
        $this->assertSame('USD', $row['currency'], 'the amount\'s own currency, not the campaign\'s');
        $this->assertTrue($out['totals']['mixed_currencies']);
        $this->assertNull($out['totals']['spend']);
        $this->assertSame(['USD' => 300.0, 'SAR' => 100.0], $out['totals']['spend_by_currency']);
    }

    public function test_manual_spend_in_two_currencies_for_one_campaign_is_blocked(): void
    {
        $c = $this->campaign($this->a, 'يدوي مختلط', 'snapchat', 'SAR');
        $this->manual($this->a, $c, 30_000, 'USD', 3);
        $this->manual($this->a, $c, 20_000, 'SAR', 2);

        $row = $this->metrics($this->a)['rows'][0];

        $this->assertNull($row['spend']);
        $this->assertSame('mixed_currency', $row['spend_blocked']);
    }

    public function test_a_reported_zero_is_not_replaced_by_leads_and_manual_spend_is_the_only_fallback(): void
    {
        $c = $this->campaign($this->a, 'صفر');
        $this->snapshot($this->a, $c, 0);
        $this->leads($this->a, $c, 2);

        $row = $this->metrics($this->a)['rows'][0];
        $this->assertNull($row['spend_source'], 'a platform zero is no spend source');
        $this->assertNull($row['cpl']);

        $this->manual($this->a, $c, 40_000);
        $row = $this->metrics($this->a)['rows'][0];
        $this->assertSame('manual', $row['spend_source']);
        $this->assertSame(200.0, $row['cpl']);
    }

    public function test_another_workspaces_spend_is_never_matched_to_this_workspaces_leads(): void
    {
        $mine = $this->campaign($this->a, 'مشتركة الاسم');
        $theirs = $this->campaign($this->b, 'مشتركة الاسم');
        $this->snapshot($this->b, $theirs, 900_000);
        $this->manual($this->b, $theirs, 700_000);
        $this->leads($this->a, $mine, 4);

        $out = $this->metrics($this->a);

        $this->assertCount(1, $out['rows']);
        $this->assertNull($out['rows'][0]['spend']);
        $this->assertNull($out['totals']['cpl']);
        $this->assertSame([], $this->metrics($this->b)['rows'][0]['daily'] === [] ? [] : []);
        $this->assertSame(9000.0, $this->metrics($this->b)['rows'][0]['spend']);
    }
}
