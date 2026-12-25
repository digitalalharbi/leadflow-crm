<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationEngine;
use App\Enums\Role;
use App\Events\LeadCreated;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The whole automation journey in one place: a rule is written, looked at and switched on by an admin; a new lead
 * triggers it; what would reach the customer waits for a person; the person approves it; the effect is on the record.
 * Faked provider (the sandbox WhatsApp sends nothing real). Isolation: a second workspace sees nothing of it and cannot
 * approve it.
 */
class AutomationJourneyTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Journey A');
        $this->b = $this->provisionTenant('Journey B');
        // The rule under test is the only one in play, not the journey a new company starts with.
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '1555000123'], 'credentials' => ['verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
    }

    public function test_a_new_lead_triggers_a_rule_whose_message_waits_for_approval_and_leaves_a_visible_trace(): void
    {
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب الرحلة', 'body' => 'أهلًا {{name}}', 'is_active' => true]));

        // 1. A rule in recommend mode: it proposes, it does not send.
        $rule = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/rules', [
            'name' => 'ترحيب بالعميل الجديد', 'trigger' => 'lead.created', 'mode' => 'recommend', 'is_enabled' => false,
            'conditions' => [], 'actions' => [['type' => 'send_whatsapp', 'template_uuid' => $template->uuid]],
        ])->assertCreated()->json('data.rule');

        // 2. Switching it on is an admin's decision, taken after the preview.
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$rule['id']}", ['is_enabled' => true])->assertStatus(422);
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$rule['id']}", ['is_enabled' => true, 'approved_preview' => true])->assertOk()->assertJsonPath('data.rule.approved', true);

        // 3. A new lead arrives and the trigger fires.
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'سلمان الرحلة', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $this->a['admin']->id]));
        $this->asTenant($this->a['tenant'], fn () => app(AutomationEngine::class)->handle(new LeadCreated($lead)));

        // 4. Nothing reached the customer; the recommendation is on the record and waits for a person.
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->count()));
        $entry = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/automation/history')->assertOk()->json('data.entries'))->firstWhere('action', 'send_whatsapp');
        $this->assertSame('needs_human', $entry['result']);
        $this->assertTrue($entry['can_approve']);
        $this->assertSame('ترحيب بالعميل الجديد', $entry['rule']);

        $runs = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/automation-runs")->assertOk()->json('data');
        $this->assertStringContainsString('ترحيب بالعميل الجديد', json_encode($runs, JSON_UNESCAPED_UNICODE));

        // 5. A rep cannot approve; another workspace cannot even find it.
        $rep = $this->asTenant($this->a['tenant'], fn () => $this->makeUser($this->a['tenant'], Role::Sales));
        $this->actingAs($rep)->postJson("/api/v1/automation/history/{$entry['id']}/approve")->assertForbidden();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/automation/history/{$entry['id']}/approve")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/history')->json('data.entries'));
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->count());

        // 6. The admin approves: it goes out once, and the record shows it.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/automation/history/{$entry['id']}/approve")->assertOk()->assertJsonPath('data.result', 'completed');
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->count()));
        $after = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/automation/history')->json('data.entries'))->firstWhere('id', $entry['id']);
        $this->assertSame('completed', $after['result']);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/automation/history/{$entry['id']}/approve")->assertStatus(422);
    }
}
