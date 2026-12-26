<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Decision metrics, real estate, content and site carry the earlier period only while the report compares: with comparison off
 * the key is not in the response, a period with no leads is null (never zero), a hidden figure is hidden in its earlier value
 * too, and another workspace's leads are in none of it.
 */
class SharedSectionsPreviousTest extends TestCase
{
    use RefreshDatabase;

    private function seedLeads(array $t, int $count, int $daysAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($count, $daysAgo) {
            foreach (range(1, $count) as $i) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665580'.self::uniqueDigits(5), 'status' => 'new', 'platform' => 'meta']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($daysAgo)]);
            }
        });
    }

    private function report(array $t, bool $compare, array $on = ['decision_metrics', 'real_estate', 'content', 'site']): array
    {
        $layout = array_map(fn (string $k) => ['key' => $k, 'on' => true], $on);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'أقسام', 'template' => 'executive', 'layout' => $layout, 'days' => 7, 'compare' => $compare])->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    private function world(): array
    {
        $a = $this->provisionTenant('Sections Prev A');
        $b = $this->provisionTenant('Sections Prev B');
        $this->seedLeads($a, 3, 2);
        $this->seedLeads($a, 2, 10);
        $this->seedLeads($b, 9, 10);

        return [$a, $b];
    }

    public function test_real_estate_carries_its_earlier_funnel_from_this_workspace_only(): void
    {
        [$a] = $this->world();
        $data = $this->report($a, true);

        $this->assertSame(3, $data['real_estate']['funnel']['leads']);
        $this->assertSame(2, $data['real_estate']['previous']['funnel']['leads'], "another workspace's 9 are not added");
        $this->assertArrayHasKey('sale', $data['real_estate']['previous']['rates']);
    }

    public function test_a_period_with_no_leads_is_null_never_zero(): void
    {
        $a = $this->provisionTenant('Sections Prev C');
        $this->seedLeads($a, 2, 2);
        $data = $this->report($a, true);

        $this->assertNull($data['real_estate']['previous']);
        $this->assertNull($data['decision_metrics']['previous']);
    }

    public function test_decision_metrics_carry_an_earlier_period_when_it_has_accepted_leads(): void
    {
        [$a] = $this->world();
        $data = $this->report($a, true);

        $this->assertArrayHasKey('previous', $data['decision_metrics']);
        $previous = $data['decision_metrics']['previous'];
        if ($previous !== null) {
            $this->assertSame(array_keys($data['decision_metrics']['metrics']), array_keys($previous['metrics']), 'the same figures, no more: a gated one is gated in its earlier value too');
            $this->assertArrayNotHasKey('cpl', $previous['metrics'], 'no cost section, so no cost figure');
        }
    }

    public function test_with_comparison_off_no_section_holds_an_earlier_figure(): void
    {
        [$a] = $this->world();
        $data = $this->report($a, false);

        $this->assertArrayNotHasKey('previous', $data['real_estate']);
        $this->assertArrayNotHasKey('previous', $data['decision_metrics']);
        foreach (['content', 'site'] as $section) {
            foreach ($data[$section] ?? [] as $row) {
                $this->assertArrayNotHasKey('previous', $row);
            }
        }
    }
}
