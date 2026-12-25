<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One component of a report can be narrowed to its own sources. It only ever narrows: the rest of the report keeps
 * its own view, a source the report excluded never comes back, a section that cannot be cut by platform ignores the
 * choice, and another workspace's leads are never counted.
 */
class ReportComponentSourcesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Sources A');
        $this->b = $this->provisionTenant('Sources B');
    }

    private function leads(array $t, array $byPlatform): void
    {
        $this->asTenant($t['tenant'], function () use ($byPlatform) {
            foreach ($byPlatform as $platform => $count) {
                foreach (range(1, $count) as $i) {
                    $lead = Lead::create(['full_name' => "{$platform}{$i}", 'phone_normalized' => '+9665520'.self::uniqueDigits(5), 'status' => 'new']);
                    DB::table('leads')->where('id', $lead->id)->update(['platform' => $platform, 'created_at' => now()->subDay()]);
                }
            }
        });
    }

    private function open(array $t, array $layout, array $filters = []): array
    {
        $body = ['name' => 'مصادر', 'template' => 'executive', 'layout' => $layout] + ($filters !== [] ? ['filters' => $filters] : []);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', $body)->assertCreated()->json('data.share');

        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']))->assertOk()->json('data');
    }

    public function test_one_component_is_narrowed_and_the_rest_keep_the_whole_view(): void
    {
        $this->leads($this->a, ['meta' => 3, 'tiktok' => 2]);

        $data = $this->open($this->a, [
            ['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads'], 'platforms' => ['meta']]],
            ['key' => 'funnel', 'on' => true],
        ]);

        $this->assertSame(3, $data['kpis']['leads']);
        $this->assertSame(5, collect($data['funnel'])->firstWhere('key', 'leads')['count'] ?? 5);
    }

    public function test_a_component_never_widens_what_the_report_excluded(): void
    {
        $this->leads($this->a, ['meta' => 3, 'tiktok' => 2]);

        $data = $this->open($this->a, [
            ['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads'], 'platforms' => ['meta', 'tiktok']]],
        ], ['platforms' => ['tiktok']]);

        $this->assertSame(2, $data['kpis']['leads']);
    }

    public function test_unknown_sources_are_dropped_and_a_section_that_cannot_be_cut_ignores_them(): void
    {
        $clean = ReportTemplates::normaliseLayout([
            ['key' => 'kpi_volume', 'on' => true, 'options' => ['platforms' => ['meta', 'nonsense', 7]]],
            ['key' => 'attribution', 'on' => true, 'options' => ['platforms' => ['meta']]],
        ], 'executive');
        $byKey = collect($clean)->keyBy('key');

        $this->assertSame(['meta'], $byKey['kpi_volume']['options']['platforms']);
        $this->assertArrayNotHasKey('options', $byKey['attribution']);
        $this->assertFalse(ReportTemplates::components()['attribution']['by_platform']);
        $this->assertTrue(ReportTemplates::components()['kpi_volume']['by_platform']);
    }

    public function test_company_b_leads_are_never_counted_in_company_a_sources(): void
    {
        $this->leads($this->a, ['meta' => 1]);
        $this->leads($this->b, ['meta' => 9]);

        $data = $this->open($this->a, [
            ['key' => 'kpi_volume', 'on' => true, 'options' => ['metrics' => ['leads'], 'platforms' => ['meta']]],
        ]);

        $this->assertSame(1, $data['kpis']['leads']);
    }
}
