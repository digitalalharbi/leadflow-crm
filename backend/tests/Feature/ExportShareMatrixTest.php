<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\DataExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * Who may export, who may build an external share link, per role, on the real routes. The intended answer is written
 * out below (200 = the call is open, 403 = refused by the server). A second workspace proves a person never reads,
 * or makes a link for, another workspace's export file.
 */
class ExportShareMatrixTest extends TestCase
{
    use RefreshDatabase;

    /** Columns: leads/export, reports/export, campaign-quality export, report-shares list, report-shares create, agent-reports, lead export request */
    private const MATRIX = [
        'admin' => [200, 200, 200, 200, 'ok', 200, 'ok'],
        'manager' => [200, 200, 200, 200, 'ok', 200, 'ok'],
        'marketing_manager' => [200, 200, 200, 200, 'ok', 200, 'ok'],
        'sales_manager' => [200, 403, 403, 403, 403, 403, 'ok'],
        'project_manager' => [403, 403, 403, 403, 403, 403, 403],
        'finance' => [403, 200, 200, 403, 403, 200, 403],
        'sales' => [403, 403, 403, 403, 403, 403, 403],
        'client_viewer' => [403, 403, 403, 403, 403, 403, 403],
        'broker_viewer' => [403, 403, 403, 403, 403, 403, 403],
    ];

    public function test_each_role_exports_and_shares_only_what_its_work_needs(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $t = $this->provisionTenant('Export A');
        $this->provisionTenant('Export B');
        $actual = [];

        foreach (array_keys(self::MATRIX) as $role) {
            $user = User::factory()->create(['tenant_id' => $t['tenant']->id, 'role' => $role]);
            $calls = [
                ['GET', '/api/v1/leads/export', []], ['GET', '/api/v1/reports/export', []], ['GET', '/api/v1/reports/campaign-quality/export', []],
                ['GET', '/api/v1/report-shares', []], ['POST', '/api/v1/report-shares', []], ['GET', '/api/v1/agent-reports', []],
                ['POST', '/api/v1/exports', ['kind' => 'leads', 'format' => 'csv']],
            ];
            $row = [];
            foreach ($calls as [$method, $path, $body]) {
                $this->app['auth']->forgetGuards();
                $status = $this->actingAs($user)->json($method, $path, $body)->getStatusCode();
                // A write that the role may do answers a validation or a created status; only 403 means "refused".
                $row[] = $method === 'POST' ? ($status === 403 ? 403 : 'ok') : $status;
            }
            $actual[$role] = $row;
        }

        $this->assertSame(self::MATRIX, $actual);
    }

    public function test_another_workspace_cannot_read_or_link_an_export_file(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Export Owner');
        $b = $this->provisionTenant('Export Other');
        $ownerA = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => Role::Admin]);
        $adminB = User::factory()->create(['tenant_id' => $b['tenant']->id, 'role' => Role::Admin]);

        $this->actingAs($ownerA)->postJson('/api/v1/exports', ['kind' => 'leads', 'format' => 'csv'])->assertSuccessful();
        $export = DataExport::withoutGlobalScopes()->where('user_id', $ownerA->id)->firstOrFail();

        $this->app['auth']->forgetGuards();
        $this->actingAs($adminB)->postJson("/api/v1/exports/{$export->uuid}/link")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $list = $this->actingAs($adminB)->getJson('/api/v1/exports')->assertOk()->json('data') ?? [];
        $this->assertSame([], array_values(array_filter($list, fn ($row) => ($row['id'] ?? $row['uuid'] ?? null) === $export->uuid)));
    }
}
