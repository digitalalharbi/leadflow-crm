<?php

namespace Tests\Feature;

use App\Domain\Analytics\AdKpis;
use PHPUnit\Framework\TestCase;

/**
 * An ad figure that was never recorded is a dash (value null with a reason); a recorded zero is a zero. They never trade places.
 */
class AdKpisAbsentIsNotZeroTest extends TestCase
{
    private function row(int $spend, int $impressions, int $clicks): object
    {
        return (object) ['spend' => $spend, 'impressions' => $impressions, 'clicks' => $clicks, 'platform' => 'meta', 'platform_leads' => 0, 'currency' => 'SAR'];
    }

    public function test_no_snapshot_at_all_is_absent_for_every_money_and_reach_figure(): void
    {
        $k = AdKpis::compute(null, (object) ['leads' => 5, 'qualified' => 2]);

        foreach (['spend', 'impressions', 'clicks', 'ctr', 'cpc', 'cpm', 'cpl', 'cost_per_qualified', 'platform_leads'] as $key) {
            $this->assertNull($k[$key]['value'], "{$key} was never recorded");
            $this->assertSame('no_spend_data', $k[$key]['reason'], $key);
        }
        $this->assertNull($k['reach']['value']);
        $this->assertSame(5, $k['leads']['value']);
    }

    public function test_a_recorded_zero_spend_is_zero_and_a_ratio_with_nothing_to_divide_by_is_absent(): void
    {
        $k = AdKpis::compute([$this->row(0, 1000, 20)], (object) ['leads' => 4, 'qualified' => 0]);

        $this->assertSame(0.0, (float) $k['spend']['value']);
        $this->assertNull($k['spend']['reason']);
        $this->assertSame(0.0, (float) $k['cpl']['value'], 'free leads cost zero');
        $this->assertSame(2.0, (float) $k['ctr']['value']);
        $this->assertNull($k['cost_per_qualified']['value'], 'no qualified lead: no cost per qualified');
        $this->assertSame('zero_denominator', $k['cost_per_qualified']['reason']);
    }

    public function test_spend_with_no_leads_has_no_cpl_not_a_zero_one(): void
    {
        $k = AdKpis::compute([$this->row(50000, 0, 0)], (object) ['leads' => 0, 'qualified' => 0]);

        $this->assertSame(500.0, (float) $k['spend']['value']);
        $this->assertNull($k['cpl']['value']);
        $this->assertNull($k['ctr']['value'], 'no impressions: no click rate');
        $this->assertNull($k['cpc']['value']);
    }
}
