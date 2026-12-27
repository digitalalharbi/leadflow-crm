<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Impersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The platform owner's read-only support session, end to end, in front of two workspaces.
 * It reads; it sends nothing and changes nothing; both ends are written to the company's own trail (and only that
 * company's); ending it kills the token and closes the record.
 */
class SupportSessionAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private function actions(int $tenantId): array
    {
        return AuditLog::withoutGlobalScopes()->where('tenant_id', $tenantId)->pluck('action')->all();
    }

    public function test_a_read_only_support_session_reads_refuses_every_write_and_ends_on_request(): void
    {
        $owner = $this->makePlatformOwner();
        $a = $this->provisionTenant('Support A');
        $b = $this->provisionTenant('Support B');

        $session = $this->actingAs($owner)->postJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}/impersonate", [
            'reason' => 'Acceptance look, read only', 'read_only' => true,
        ])->assertCreated();
        $token = $session->json('data.token');
        $as = fn () => $this->withHeader('Authorization', 'Bearer '.$token);

        // Started: the company's own trail says support was inside; the other company's says nothing.
        $this->assertContains('support.session_started', $this->actions($a['tenant']->id));
        $this->assertNotContains('support.session_started', $this->actions($b['tenant']->id));

        // It reads what the person reads, and only that workspace.
        $this->app['auth']->forgetGuards();
        $as()->getJson('/api/v1/leads')->assertOk();

        // No write of any kind, a send included: refused by the guard before any controller runs.
        foreach ([
            ['POST', '/api/v1/leads', ['full_name' => 'x', 'phone' => '0512345678']],
            ['POST', '/api/v1/messaging/test-send', ['channel' => 'email', 'to' => 'x@example.test']],
            ['PATCH', '/api/v1/settings/branding', ['company_name' => 'changed']],
            ['POST', '/api/v1/access/roles', ['name' => 'x', 'base_role' => 'sales', 'grants' => []]],
        ] as [$method, $uri, $body]) {
            $this->app['auth']->forgetGuards();
            $as()->json($method, $uri, $body)->assertForbidden()->assertJsonPath('errors.support_session.0', 'read_only');
        }
        $this->assertSame(0, $a['tenant']->leads()->count());

        // Ending it: the token stops working, the record closes, both trails say so.
        $this->app['auth']->forgetGuards();
        $as()->postJson('/api/v1/auth/impersonation/stop')->assertOk();
        $this->app['auth']->forgetGuards();
        $as()->getJson('/api/v1/leads')->assertUnauthorized();

        $record = Impersonation::where('tenant_id', $a['tenant']->id)->firstOrFail();
        $this->assertNotNull($record->ended_at);
        $this->assertContains('support.session_ended', $this->actions($a['tenant']->id));
        $this->assertNotContains('support.session_ended', $this->actions($b['tenant']->id));
    }

    public function test_the_company_cannot_start_or_list_support_sessions(): void
    {
        $a = $this->provisionTenant('Support C');

        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/impersonations')->assertNotFound();
        $this->actingAs($a['admin'])->postJson("/api/v1/super-admin/tenants/{$a['tenant']->uuid}/impersonate", ['reason' => 'self entry attempt'])->assertNotFound();
    }
}
