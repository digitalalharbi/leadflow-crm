<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Deleting a project or company, changing who belongs to a company, and setting or removing the workspace's
 * AI key are changes of access, credentials and data — each leaves a row in the company's own audit trail,
 * and never the secret itself. A second workspace never sees those rows.
 */
class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        // Nothing here may depend on a network: a stray request is an exception, and the one call the key test makes is faked.
        Http::preventStrayRequests();
        $this->t = $this->provisionTenant('Audit Coverage Co');
    }

    private function actions(?array $tenant = null): array
    {
        // Sorted: a trail is a set of facts here, and no assertion may lean on the order Postgres happens to return.
        return $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => AuditLog::query()->orderBy('id')->pluck('action')->all());
    }

    public function test_project_lifecycle_is_audited(): void
    {
        $admin = $this->t['admin'];
        $uuid = $this->actingAs($admin)->postJson('/api/v1/projects', ['name' => 'مشروع التدقيق'])->assertCreated()->json('data.project.id');
        $this->actingAs($admin)->patchJson("/api/v1/projects/{$uuid}", ['name' => 'اسم جديد'])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/v1/projects/{$uuid}")->assertOk();

        foreach (['project.created', 'project.updated', 'project.deleted'] as $action) {
            $this->assertContains($action, $this->actions());
        }
    }

    public function test_company_lifecycle_and_membership_are_audited(): void
    {
        $admin = $this->t['admin'];
        $member = $this->makeUser($this->t['tenant']);
        $uuid = $this->actingAs($admin)->postJson('/api/v1/companies', ['name' => 'شركة التدقيق'])->assertCreated()->json('data.company.id');
        $this->actingAs($admin)->patchJson("/api/v1/companies/{$uuid}", ['name' => 'شركة معدلة'])->assertOk();
        $this->actingAs($admin)->putJson("/api/v1/companies/{$uuid}/members", ['user_ids' => [$member->uuid]])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/v1/companies/{$uuid}")->assertOk();

        foreach (['company.created', 'company.updated', 'company.members_changed', 'company.deleted'] as $action) {
            $this->assertContains($action, $this->actions());
        }
    }

    public function test_the_ai_key_being_set_or_removed_is_audited_without_the_key(): void
    {
        $admin = $this->t['admin'];
        $secret = 'sk-test-'.str_repeat('a1B2', 8);
        // Setting a key tests it with one call to the model; that call is answered here, never by the network.
        Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => 'OK']]], 200)]);
        $this->actingAs($admin)->putJson('/api/v1/agents/ai', ['api_key' => $secret])->assertOk();
        $this->actingAs($admin)->deleteJson('/api/v1/agents/ai')->assertOk();

        $this->assertContains('ai_key.set', $this->actions());
        $this->assertContains('ai_key.removed', $this->actions());
        $dump = $this->asTenant($this->t['tenant'], fn () => json_encode(AuditLog::all()->toArray()));
        $this->assertStringNotContainsString($secret, $dump);
    }

    public function test_a_template_being_deleted_is_audited_and_another_workspace_cannot_see_the_trail(): void
    {
        $other = $this->provisionTenant('Other Audit Co');
        // The same template every run: `first()` without an order is whichever row Postgres returns first.
        $template = $this->asTenant($this->t['tenant'], fn () => MessageTemplate::query()->orderBy('id')->first());
        $this->assertNotNull($template);
        $this->actingAs($this->t['admin'])->deleteJson("/api/v1/message-templates/{$template->uuid}")->assertSuccessful();

        $this->assertContains('message_template.deleted', $this->actions());
        $this->assertNotContains('message_template.deleted', $this->actions($other));
    }
}
