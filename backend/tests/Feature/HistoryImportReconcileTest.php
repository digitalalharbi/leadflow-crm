<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Models\Import;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** After a synthetic history import: what was filed against what the file held, with reasons and no personal data; and one workspace's import never moves another's. */
class HistoryImportReconcileTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Event::fake([LeadAssigned::class, LeadCreated::class, LeadReplied::class, LeadSignal::class, LeadStageChanged::class, LeadQualified::class]);
        $this->a = $this->provisionTenant('Recon Alpha');
        $this->b = $this->provisionTenant('Recon Beta');
        config(['integrations.history_import.workspaces' => [$this->a['tenant']->slug]]);
    }

    private function upload(array $t): Import
    {
        // Synthetic rows only.
        Storage::put('imports/r.csv', "phone,date,name\n0501110001,2026-01-05,Sample One\n+966501110001,2026-02-01,Sample One Again\n0501110002,2026-03-10,Sample Two\nnotaphone,2026-03-11,Sample Bad\n0501110003,,Sample NoDate\n");

        return $this->asTenant($t['tenant'], fn () => Import::create(['user_id' => $t['admin']->id, 'original_filename' => 'r.csv', 'path' => 'imports/r.csv', 'status' => Import::MAPPING, 'headers' => ['phone', 'date', 'name']]));
    }

    private function mapping(): array
    {
        return ['mapping' => ['phone' => 'phone', 'date' => 'received_at', 'name' => 'full_name']];
    }

    public function test_before_anything_is_filed_the_outcome_is_a_dash_not_a_zero(): void
    {
        $import = $this->upload($this->a);

        $report = $this->actingAs($this->a['admin'])->getJson("/api/v1/imports/{$import->uuid}/history/reconcile")->assertOk()->json('data.report');

        $this->assertNull($report['source_rows']);
        $this->assertFalse($report['filed']);
        $this->assertNull($report['imported']);
        $this->assertNull($report['unmatched']);
    }

    public function test_the_filed_import_is_set_against_the_file_with_reasons_and_no_personal_data_and_the_other_workspace_is_untouched(): void
    {
        $import = $this->upload($this->a);
        $before = Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count();

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/dry-run", $this->mapping())->assertOk();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/approve")->assertOk();

        $res = $this->actingAs($this->a['admin'])->getJson("/api/v1/imports/{$import->uuid}/history/reconcile")->assertOk();
        $report = $res->json('data.report');

        $this->assertSame(5, $report['source_rows']);
        $this->assertTrue($report['filed']);
        $this->assertSame(2, $report['imported']);
        $this->assertSame(1, $report['duplicate']);
        $this->assertEquals(['no_valid_phone' => 1, 'no_date' => 1], $report['refused_in_analysis']);
        $this->assertSame($report['source_rows'], $report['imported'] + $report['duplicate'] + $report['failed'] + $report['rolled_back'] + $report['unmatched']);

        $body = $res->getContent();
        foreach (['0501110001', '501110001', 'Sample', 'imports/r.csv', 'r.csv'] as $personal) {
            $this->assertStringNotContainsString($personal, $body);
        }

        $this->assertSame($before, Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
        $this->actingAs($this->b['admin'])->getJson("/api/v1/imports/{$import->uuid}/history/reconcile")->assertNotFound();
    }

    public function test_a_workspace_the_owner_did_not_name_gets_a_refusal(): void
    {
        $import = $this->upload($this->b);
        $this->actingAs($this->b['admin'])->getJson("/api/v1/imports/{$import->uuid}/history/reconcile")->assertForbidden();

    }
}
