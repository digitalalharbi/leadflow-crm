<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What the buyer told the form (purpose, payment, timeline, rooms, budget) as breakdown dimensions, from columns the lead
 * already carries. Every row's count is the length of the list its link opens, another workspace's answers are in none of it,
 * and a shared report gets the counts with no list links.
 */
class LeadBreakdownPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $row): void
    {
        $this->asTenant($t['tenant'], function () use ($row) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665590'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
            DB::table('leads')->where('id', $lead->id)->update($row + ['created_at' => now()->subDay()]);
        });
    }

    private function world(): array
    {
        $a = $this->provisionTenant('Purchase A');
        $b = $this->provisionTenant('Purchase B');
        $this->lead($a, ['purchase_purpose' => 'سكن', 'payment_method' => 'كاش', 'purchase_timeline' => 'خلال شهر', 'bedrooms' => 3, 'budget_max' => 450000]);
        $this->lead($a, ['purchase_purpose' => 'سكن', 'payment_method' => 'تمويل', 'purchase_timeline' => 'خلال شهر', 'bedrooms' => 3, 'budget_max' => 900000]);
        $this->lead($a, ['purchase_purpose' => 'استثمار', 'payment_method' => 'كاش', 'purchase_timeline' => '3 أشهر', 'bedrooms' => 2, 'budget_min' => 1500000]);
        $this->lead($a, []);
        foreach (range(1, 5) as $i) {
            $this->lead($b, ['purchase_purpose' => 'سكن', 'payment_method' => 'كاش', 'purchase_timeline' => 'خلال شهر', 'bedrooms' => 3, 'budget_max' => 450000]);
        }

        return [$a, $b];
    }

    public function test_every_row_count_is_the_length_of_its_list_and_another_workspace_is_not_in_it(): void
    {
        [$a] = $this->world();

        foreach (['purchase_purpose', 'payment_method', 'purchase_timeline', 'bedrooms', 'budget'] as $dimension) {
            $data = $this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension='.$dimension.'&date_from='.now()->subDays(7)->toDateString())->assertOk()->json('data');
            $this->assertSame(4, $data['total'], "{$dimension}: the workspace's own 4 leads, not B's 5");

            foreach ($data['rows'] as $row) {
                if ($row['href'] === null) {
                    $this->assertNull($row['value'], 'only the no-answer row has no link');

                    continue;
                }

                $list = $this->actingAs($a['admin'])->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total');
                $this->assertSame($row['count'], $list, "{$dimension} = {$row['value']}");
            }
        }

        $budget = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=budget')->json('data.rows'));
        $this->assertSame(1, $budget->firstWhere('value', 'lt_500k')['count']);
        $this->assertSame(1, $budget->firstWhere('value', '500k_1m')['count']);
        $this->assertSame(1, $budget->firstWhere('value', '1m_2m')['count'], 'a lead with only a lower budget is banded by it');
        $this->assertSame(1, $budget->firstWhere('value', null)['count']);

        $rooms = collect($this->actingAs($a['admin'])->getJson('/api/v1/analytics/breakdown?dimension=bedrooms')->json('data.rows'));
        $this->assertSame(2, $rooms->firstWhere('value', '3')['count']);
    }

    public function test_a_shared_report_carries_the_counts_and_no_list_links(): void
    {
        [$a] = $this->world();
        $share = $this->actingAs($a['admin'])->postJson('/api/v1/report-shares', ['name' => 'شراء', 'template' => 'executive', 'layout' => [['key' => 'breakdown', 'on' => true]], 'days' => 7, 'filters' => ['dimension' => 'budget']])->assertCreated()->json('data.share');
        $data = $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.breakdown');

        $this->assertSame('budget', $data['dimension']);
        $this->assertSame(4, $data['total']);
        foreach ($data['rows'] as $row) {
            $this->assertNull($row['href'] ?? null);
        }
    }
}
