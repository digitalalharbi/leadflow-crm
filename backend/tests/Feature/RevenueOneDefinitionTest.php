<?php

namespace Tests\Feature;

use App\Domain\Analytics\LeadFunnel;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revenue is the deal value of won leads, defined once: the single total and the grouped select agree, and another
 * workspace's won deal is in neither (isolation).
 */
class RevenueOneDefinitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_total_and_the_grouped_select_agree_and_ignore_another_workspace(): void
    {
        $a = $this->provisionTenant('Revenue A');
        $b = $this->provisionTenant('Revenue B');

        $deal = function (array $t, string $status, int $value) {
            $this->asTenant($t['tenant'], function () use ($status, $value) {
                $lead = Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665051'.self::uniqueDigits(5), 'status' => $status]);
                DB::table('leads')->where('id', $lead->id)->update(['deal_value_minor' => $value]);
            });
        };
        $deal($a, 'won', 100000);
        $deal($a, 'won', 50000);
        $deal($a, 'lost', 999999);
        $deal($b, 'won', 7000000);

        [$total, $grouped] = $this->asTenant($a['tenant'], fn () => [
            LeadFunnel::wonRevenue(Lead::query()),
            (int) Lead::query()->reorder()->selectRaw(LeadFunnel::wonRevenueSelect())->value('revenue_minor'),
        ]);

        $this->assertSame(150000, $total);
        $this->assertSame($total, $grouped);
    }
}
