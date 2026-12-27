<?php

namespace Tests\Feature;

use App\Models\AutomationRule;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A rule that can reach a customer starts only after an admin has seen who it would reach and approved exactly what it
 * does. Not at creation, and not by editing a rule that is already running.
 */
class AutomationSendsOnlyWithApprovalTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Approval A');
        $this->b = $this->provisionTenant('Approval B');
    }

    private function body(array $actions, array $extra = []): array
    {
        return ['name' => 'قاعدة', 'trigger' => 'lead.created', 'conditions' => [], 'actions' => $actions] + $extra;
    }

    private function send(): array
    {
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'تعريف '.self::uniqueDigits(4), 'body' => 'مرحبًا {{name}}', 'is_active' => true]));

        return [['type' => 'send_whatsapp', 'template_uuid' => $template->uuid]];
    }

    public function test_a_rule_created_with_a_customer_message_is_off_until_an_admin_approves_it(): void
    {
        $id = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/rules', $this->body($this->send(), ['is_enabled' => true]))->assertCreated()->json('data.rule.id');

        $rule = $this->asTenant($this->a['tenant'], fn () => AutomationRule::where('uuid', $id)->first());
        $this->assertFalse((bool) $rule->is_enabled, 'created off: it reaches nobody yet');
        $this->assertFalse($rule->isApproved());
    }

    public function test_editing_a_running_rule_to_send_to_customers_asks_again(): void
    {
        $id = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/rules', $this->body([['type' => 'notify', 'audience' => 'owner', 'message' => 'x']]))->assertCreated()->json('data.rule.id');
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$id}", ['is_enabled' => true, 'approved_preview' => true])->assertOk();

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$id}", ['actions' => $this->send()])->assertStatus(422);

        $rule = $this->asTenant($this->a['tenant'], fn () => AutomationRule::where('uuid', $id)->first());
        $this->assertCount(1, $rule->actions);
        $this->assertSame('notify', $rule->actions[0]['type'], 'the running rule still does what was approved');

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$id}", ['actions' => $this->send(), 'approved_preview' => true])->assertOk();
        $this->assertTrue($this->asTenant($this->a['tenant'], fn () => AutomationRule::where('uuid', $id)->first()->isApproved()));
    }

    public function test_another_workspace_cannot_approve_or_switch_on_this_workspaces_rule(): void
    {
        $id = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/rules', $this->body($this->send()))->assertCreated()->json('data.rule.id');

        $this->actingAs($this->b['admin'])->patchJson("/api/v1/automation/rules/{$id}", ['is_enabled' => true, 'approved_preview' => true])->assertNotFound();
        $this->assertFalse((bool) $this->asTenant($this->a['tenant'], fn () => AutomationRule::where('uuid', $id)->first()->is_enabled));
    }
}
