<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Import;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A history import is analysed first (nothing written), approved by a named admin, and reversible. Only a workspace the
 * platform owner named may do any of it, and a workspace never sees or touches another's import.
 */
class HistoryImportLedgerTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->a = $this->provisionTenant('Ledger Alpha');
        $this->b = $this->provisionTenant('Ledger Beta');
        config(['integrations.history_import.workspaces' => [$this->a['tenant']->slug]]);
    }

    private function upload(array $t): Import
    {
        $csv = "phone,date,name\n0501110001,2026-01-05,Ali\n+966501110001,2026-02-01,Ali Again\n0501110002,2026-03-10,Sara\nnotaphone,2026-03-11,Bad\n0501110003,,NoDate\n";
        Storage::put('imports/h.csv', $csv);

        return $this->asTenant($t['tenant'], fn () => Import::create(['user_id' => $t['admin']->id, 'original_filename' => 'h.csv', 'path' => 'imports/h.csv', 'status' => Import::MAPPING, 'headers' => ['phone', 'date', 'name']]));
    }

    private function leads(array $t): int
    {
        return Lead::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->count();
    }

    private function mapping(): array
    {
        return ['mapping' => ['phone' => 'phone', 'date' => 'received_at', 'name' => 'full_name']];
    }

    public function test_the_analysis_counts_people_by_phone_refuses_what_cannot_be_filed_and_writes_no_lead(): void
    {
        $import = $this->upload($this->a);

        $report = $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/dry-run", $this->mapping())->assertOk()->json('data.report');

        $this->assertSame(5, $report['rows']);
        $this->assertSame(3, $report['valid']);
        $this->assertSame(2, $report['unique_customers'], 'one phone written two ways is one customer');
        $this->assertSame(1, $report['repeat_registrations']);
        $this->assertSame(2, $report['refused']);
        $this->assertSame(['no_valid_phone' => 1, 'no_date' => 1], $report['refused_by_reason']);
        $this->assertSame(0, $this->leads($this->a));
    }

    public function test_nothing_is_filed_without_the_analysis_and_an_approval_files_quietly_under_the_real_dates_and_can_be_rolled_back(): void
    {
        $import = $this->upload($this->a);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/approve")->assertStatus(409);
        $this->assertSame(0, $this->leads($this->a));

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/dry-run", $this->mapping())->assertOk();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/approve")->assertOk();

        $this->assertSame(2, $this->leads($this->a));
        $filed = Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->orderBy('created_at')->get();
        $this->assertSame('2026-01-05', $filed->first()->created_at->toDateString(), 'filed under the date it was really made');
        $this->assertNotNull($filed->first()->history_imported_at);
        $this->assertSame($this->a['admin']->id, $import->fresh()->approved_by);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/rollback")->assertOk()->assertJsonPath('data.rolled_back_leads', 2);
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->whereNull('deleted_at')->count());
        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/rollback")->assertStatus(409);
    }

    public function test_a_workspace_the_owner_did_not_name_cannot_analyse_approve_or_roll_back_and_cannot_touch_anothers_import(): void
    {
        $mine = $this->upload($this->b);
        $this->actingAs($this->b['admin'])->postJson("/api/v1/imports/{$mine->uuid}/history/dry-run", $this->mapping())->assertForbidden();

        $theirs = $this->upload($this->a);
        $this->actingAs($this->b['admin'])->postJson("/api/v1/imports/{$theirs->uuid}/history/dry-run", $this->mapping())->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/imports/{$theirs->uuid}/history/approve")->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/imports/{$theirs->uuid}/history/rollback")->assertNotFound();
        $this->assertSame(0, $this->leads($this->b));
        $this->assertNull($theirs->fresh()->dry_run_report);
    }

    public function test_by_default_no_workspace_is_named(): void
    {
        config(['integrations.history_import.workspaces' => []]);
        $import = $this->upload($this->a);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/dry-run", $this->mapping())->assertForbidden();
    }

    public function test_a_date_column_is_required(): void
    {
        $import = $this->upload($this->a);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$import->uuid}/history/dry-run", ['mapping' => ['phone' => 'phone']])->assertStatus(422);
    }

    public function test_the_screen_is_offered_only_to_an_admin_of_a_named_workspace(): void
    {
        $this->actingAs($this->a['admin'])->getJson('/api/v1/imports/history/status')->assertOk()->assertJsonPath('data.enabled', true);
        $this->actingAs($this->b['admin'])->getJson('/api/v1/imports/history/status')->assertOk()->assertJsonPath('data.enabled', false);

        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($rep)->getJson('/api/v1/imports/history/status')->assertOk()->assertJsonPath('data.enabled', false);

        config(['integrations.history_import.workspaces' => []]);
        $this->actingAs($this->a['admin'])->getJson('/api/v1/imports/history/status')->assertJsonPath('data.enabled', false);
    }
}
