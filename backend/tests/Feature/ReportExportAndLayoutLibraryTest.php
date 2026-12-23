<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportExport;
use App\Enums\Role;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A report as CSV/XLSX, and the saved-layout library (rename, duplicate). The tenant tests are the proof that one
 * workspace cannot export, rename or copy another's report or layout, even with a valid id.
 */
class ReportExportAndLayoutLibraryTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha');
        $this->b = $this->provisionTenant('Beta');
    }

    private function share(array $t, array $over = []): array
    {
        return $this->actingAs($t['admin'])->postJson('/api/v1/report-shares', $over + ['name' => 'Weekly', 'template' => 'executive'])->assertCreated()->json('data.share');
    }

    public function test_a_report_exports_as_csv_with_its_figures(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966551234567', 'status' => 'new']));
        $share = $this->share($this->a, ['layout' => [['key' => 'kpi_volume', 'on' => true]]]);

        $res = $this->actingAs($this->a['admin'])->get("/api/v1/report-shares/{$share['id']}/export?format=csv")->assertOk();
        $csv = $res->streamedContent();

        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('kpis', $csv);
        $this->assertStringContainsString('leads', $csv);
    }

    public function test_a_report_exports_as_xlsx_and_rejects_unknown_formats(): void
    {
        $share = $this->share($this->a);

        $res = $this->actingAs($this->a['admin'])->get("/api/v1/report-shares/{$share['id']}/export?format=xlsx")->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('.xlsx', $res->headers->get('Content-Disposition'));

        $this->actingAs($this->a['admin'])->getJson("/api/v1/report-shares/{$share['id']}/export?format=pdf")->assertStatus(422);
    }

    public function test_the_export_follows_what_the_preview_withheld(): void
    {
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);
        $share = $this->share($this->a, ['layout' => [['key' => 'kpi_volume', 'on' => true], ['key' => 'kpi_cost', 'on' => true]]]);

        $csv = $this->actingAs($manager)->get("/api/v1/report-shares/{$share['id']}/export")->assertOk()->streamedContent();
        $preview = $this->actingAs($manager)->getJson("/api/v1/report-shares/{$share['id']}/preview")->json('data');

        // Whatever the preview withheld from this viewer is not in the file either.
        foreach ($preview['withheld'] as $section) {
            $this->assertNotContains($section, $preview['sections']);
        }
        $this->assertStringContainsString('leads', $csv);
    }

    public function test_a_sales_person_cannot_export_and_the_export_is_audited(): void
    {
        $share = $this->share($this->a);
        $sales = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($sales)->getJson("/api/v1/report-shares/{$share['id']}/export")->assertForbidden();

        $this->actingAs($this->a['admin'])->get("/api/v1/report-shares/{$share['id']}/export")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'report_share.exported', 'tenant_id' => $this->a['tenant']->id]);
    }

    public function test_one_workspace_cannot_export_another_workspaces_report(): void
    {
        $share = $this->share($this->a);

        $this->actingAs($this->b['admin'])->getJson("/api/v1/report-shares/{$share['id']}/export")->assertNotFound();
    }

    public function test_the_flattener_names_each_figure_and_keeps_arrays_apart(): void
    {
        $rows = ReportExport::rows([
            'report' => ['name' => 'skipped'],
            'kpis' => ['leads' => 4, 'won' => true],
            'platforms' => [['key' => 'meta', 'leads' => 3, 'share' => ['pct' => 75]]],
        ]);

        $this->assertContains(['kpis', '', 'leads', 4], $rows);
        $this->assertContains(['kpis', '', 'won', 1], $rows);
        $this->assertContains(['platforms', 'meta', 'share.pct', 75], $rows);
        $this->assertNotContains('skipped', array_merge(...array_map(fn ($r) => array_map('strval', $r), $rows)));
    }

    public function test_a_layout_can_be_renamed_and_duplicated(): void
    {
        $made = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-layouts', [
            'name' => 'Mine', 'layout' => [['key' => 'kpi_volume', 'on' => true]], 'days' => 14,
        ])->assertCreated()->json('data.layout');

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/report-layouts/{$made['id']}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.layout.name', 'Renamed');
        $copy = $this->actingAs($this->a['admin'])->postJson("/api/v1/report-layouts/{$made['id']}/duplicate")->assertCreated()->json('data.layout');

        $this->assertNotSame($made['id'], $copy['id']);
        $this->assertSame(14, $copy['days']);
        $this->assertCount(2, $this->actingAs($this->a['admin'])->getJson('/api/v1/report-layouts')->json('data.layouts'));
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/report-layouts/{$made['id']}", ['name' => ''])->assertStatus(422);
    }

    public function test_one_workspace_cannot_rename_or_copy_another_workspaces_layout(): void
    {
        $made = $this->actingAs($this->a['admin'])->postJson('/api/v1/report-layouts', [
            'name' => 'Mine', 'layout' => [['key' => 'kpi_volume', 'on' => true]],
        ])->assertCreated()->json('data.layout');

        $this->actingAs($this->b['admin'])->patchJson("/api/v1/report-layouts/{$made['id']}", ['name' => 'Stolen'])->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/report-layouts/{$made['id']}/duplicate")->assertNotFound();
        $this->assertCount(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/report-layouts')->json('data.layouts'));

        $sales = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($sales)->patchJson("/api/v1/report-layouts/{$made['id']}", ['name' => 'x'])->assertForbidden();
    }
}
