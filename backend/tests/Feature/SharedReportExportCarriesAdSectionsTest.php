<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;

/** The file a reader downloads carries the ad, form and ad-comparison sections, with the same hiding as the page. */
class SharedReportExportCarriesAdSectionsTest extends AdSectionsFixture
{
    private function csv(array $t, array $on): string
    {
        $layout = array_map(fn (string $key) => ['key' => $key, 'on' => in_array($key, $on, true)], ReportTemplates::SECTIONS);
        $share = $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', ['name' => 'تصدير', 'template' => 'executive', 'layout' => $layout, 'allow_download' => true])->assertCreated()->json('data.share');
        $response = $this->get('/api/v1/shared/reports/'.basename($share['url']).'/export?format=csv')->assertOk();

        return (string) ($response->streamedContent() ?: $response->getContent());
    }

    public function test_the_export_has_the_three_sections_without_money_or_people_and_without_another_workspace(): void
    {
        $a = $this->provisionTenant('Export Ads A');
        $b = $this->provisionTenant('Export Ads B');
        $w = $this->seedAdWork($a, 'a');
        $this->seedAdWork($b, 'b');

        $off = $this->csv($a, ['kpi_volume', 'ads', 'forms', 'ad_comparison']);

        foreach (['ads', 'forms', 'ad_comparison'] as $section) {
            $this->assertStringContainsString($section, $off, "the {$section} section is missing from the file");
        }
        $this->assertStringContainsString($w['ad1']->name, $off);
        $this->assertStringContainsString($w['f1']->name, $off);
        $this->assertStringNotContainsString('spend', $off);
        $this->assertStringNotContainsString('cpl', $off);
        $this->assertStringNotContainsString(self::NAME, $off);
        $this->assertStringNotContainsString(self::EMAIL, $off);
        $this->assertStringNotContainsString('إعلان واحد b', $off);
        $this->assertStringNotContainsString('نموذج واحد b', $off);

        $on = $this->csv($a, ['kpi_volume', 'kpi_cost', 'ads', 'ad_comparison']);
        $this->assertStringContainsString('spend', $on);
        $this->assertStringContainsString('previous_leads', $on);
    }
}
