<?php

namespace Tests\Feature;

use App\Domain\Campaigns\CampaignMetrics;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cost per opportunity: spend over the leads that reached Qualified or past it and were not lost (the one funnel
 * definition), and absent, never zero, when nothing was spent. Isolation: another workspace's spend and leads are not read.
 */
class OpportunityCostTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, Campaign $c, string $status): void
    {
        $this->asTenant($t['tenant'], function () use ($c, $status) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665515'.self::uniqueDigits(5), 'status' => $status, 'platform' => $c->platform]);
            DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $c->id, 'created_at' => now()->subDay()]);
        });
    }

    private function metrics(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => (new CampaignMetrics($t['admin'], CarbonImmutable::now()->subDays(10)->startOfDay(), CarbonImmutable::now()->endOfDay()))->rows());
    }

    public function test_cost_per_opportunity_counts_qualified_or_later_not_lost_and_is_null_without_spend(): void
    {
        $a = $this->provisionTenant('Opp A');
        $b = $this->provisionTenant('Opp B');
        [$paid, $free] = $this->asTenant($a['tenant'], function () {
            $paid = Campaign::create(['platform' => 'meta', 'name' => 'مدفوعة', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            $free = Campaign::create(['platform' => 'tiktok', 'name' => 'بلا صرف', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $paid->id, 'date' => now()->subDays(2)->toDateString(), 'spend_minor' => 90000, 'currency' => 'SAR']);

            return [$paid, $free];
        });

        foreach (['new', 'contacted', 'qualified', 'appointment', 'won', 'lost'] as $status) {
            $this->lead($a, $paid, $status);
            $this->lead($a, $free, $status);
        }

        // Another workspace spends and qualifies too; none of it reaches the first workspace's numbers.
        $other = $this->asTenant($b['tenant'], fn () => Campaign::create(['platform' => 'meta', 'name' => 'مدفوعة', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']));
        $this->lead($b, $other, 'qualified');

        $rows = collect($this->metrics($a))->keyBy('name');

        $this->assertSame(3, $rows['مدفوعة']['opportunities']);
        $this->assertSame(300.0, $rows['مدفوعة']['cost_per_opportunity']);
        $this->assertSame(3, $rows['بلا صرف']['opportunities']);
        $this->assertNull($rows['بلا صرف']['cost_per_opportunity'], 'no spend recorded, so no cost, never zero');
        $this->assertCount(2, $rows);
    }
}
