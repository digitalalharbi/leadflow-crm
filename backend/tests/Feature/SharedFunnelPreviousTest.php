<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The funnel in a shared report carries the period before each step only while the report compares: with
 * comparison off the response holds no earlier figure at all (the page hiding it would not be enough), a
 * period before with no leads is null rather than zero, and another workspace's leads change nothing.
 */
class SharedFunnelPreviousTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, int $count, int $daysAgo, string $status = 'new'): void
    {
        $this->asTenant($t['tenant'], function () use ($count, $daysAgo, $status) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665550'.self::uniqueDigits(5), 'status' => $status, 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($daysAgo)]);
            }
        });
    }

    private function funnel(array $t, bool $compare): array
    {
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'قمع', 'template' => 'executive', 'layout' => [['key' => 'funnel', 'on' => true]], 'days' => 7, 'compare' => $compare])->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data.funnel');
    }

    public function test_the_previous_period_is_in_the_response_only_when_the_report_compares(): void
    {
        $a = $this->provisionTenant('Funnel Prev A');
        $b = $this->provisionTenant('Funnel Prev B');
        $this->seedLeads($a, 4, 2);
        $this->seedLeads($a, 2, 10);
        $this->seedLeads($b, 9, 10);

        $on = collect($this->funnel($a, true));
        $this->assertSame(2, $on->firstWhere('key', 'leads')['previous'], 'the earlier period, counted for this workspace only');

        $off = $this->funnel($a, false);
        foreach ($off as $step) {
            $this->assertArrayNotHasKey('previous', $step, 'with comparison off the server sends no earlier figure');
        }
        $this->assertStringNotContainsString('"previous"', json_encode($off));
    }

    public function test_a_period_before_with_no_leads_is_absent_not_zero(): void
    {
        $a = $this->provisionTenant('Funnel Prev Empty');
        $this->seedLeads($a, 3, 2);

        foreach ($this->funnel($a, true) as $step) {
            $this->assertArrayHasKey('previous', $step);
            $this->assertNull($step['previous'], $step['key']);
        }
    }
}
