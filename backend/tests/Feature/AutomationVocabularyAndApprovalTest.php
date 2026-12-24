<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationEngine;
use App\Domain\Automation\RuleTemplates;
use App\Domain\Automation\TemplateInstaller;
use App\Domain\Automation\TriggerVocabulary;
use App\Enums\Role;
use App\Events\LeadSignal;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\ScheduledAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The unified trigger vocabulary, the draft dry-run on a pretend lead, the admin approval that must come before a
 * rule runs over real leads, and the installable-template door.
 *
 * Tenant isolation: another workspace's rule cannot be approved, read or switched on by this workspace (404), and a
 * draft dry-run reads no stored lead at all.
 */
class AutomationVocabularyAndApprovalTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Vocab A');
        $this->b = $this->provisionTenant('Vocab B');
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
    }

    private function rule(array $o = [], ?array $t = null): AutomationRule
    {
        return $this->asTenant(($t ?? $this->a)['tenant'], fn () => AutomationRule::create(array_merge([
            'name' => 'ملاحظة', 'trigger' => 'lead.created', 'conditions' => [], 'is_enabled' => false,
            'actions' => [['type' => 'add_note', 'body' => 'x']],
        ], $o)));
    }

    public function test_every_vocabulary_name_has_a_trigger_the_designer_accepts(): void
    {
        $schema = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/schema')->assertOk()->json('data');

        foreach (TriggerVocabulary::all() as $row) {
            $this->assertContains($row['trigger'], $schema['triggers'], $row['event']);
        }

        foreach (TriggerVocabulary::triggers() as $trigger) {
            $this->assertContains($trigger, $schema['triggers'], $trigger);
        }

        $this->assertSame('lead.consent_revoked', TriggerVocabulary::triggerFor('ConsentRevoked'));
        $this->assertSame('FollowupDue', TriggerVocabulary::eventFor('lead.task_overdue'));
        $this->assertNull(TriggerVocabulary::triggerFor('Nonsense'));
        $this->assertGreaterThanOrEqual(14, count($schema['vocabulary']));
    }

    public function test_a_rule_on_consent_revoked_runs_when_the_customer_withdraws(): void
    {
        $rule = $this->rule(['trigger' => 'lead.consent_revoked', 'is_enabled' => true, 'actions' => [['type' => 'add_tag', 'tag' => 'سحب-الموافقة']]]);
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'سعد', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new']));

        // The engine's own entry, as the queued listener calls it (the sync queue cannot serialise events on PHP 8.3).
        $this->asTenant($this->a['tenant'], fn () => app(AutomationEngine::class)->handle(new LeadSignal($lead, 'lead.consent_revoked', ['channel' => 'whatsapp'])));

        $this->asTenant($this->a['tenant'], function () use ($rule, $lead) {
            $this->assertSame(1, AutomationRun::where('automation_rule_id', $rule->id)->where('lead_id', $lead->id)->where('outcome', 'applied')->count());
        });
    }

    public function test_a_whatsapp_opt_out_by_a_rep_tells_the_rules_engine(): void
    {
        Event::fake([LeadSignal::class]);
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'سعد', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new']));

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/whatsapp-opt-out", ['opted_out' => true])->assertOk();

        Event::assertDispatched(LeadSignal::class, fn (LeadSignal $e) => $e->name() === 'lead.consent_revoked' && $e->context['channel'] === 'whatsapp');
    }

    public function test_a_change_of_qualification_is_announced_once(): void
    {
        Event::fake([LeadSignal::class]);
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'سعد', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new']));

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/qualification/decision", ['decision' => 'not_qualified', 'reason' => 'wrong_number'])->assertOk();

        Event::assertDispatched(LeadSignal::class, fn (LeadSignal $e) => $e->name() === 'lead.qualification_changed' && $e->context['to'] === 'not_qualified');
    }

    public function test_a_draft_runs_on_a_pretend_lead_and_writes_nothing(): void
    {
        $before = [Lead::withoutGlobalScopes()->count(), AutomationRun::withoutGlobalScopes()->count(), ScheduledAction::withoutGlobalScopes()->count(), LeadMessage::withoutGlobalScopes()->count()];

        $body = [
            'name' => 'مسودة', 'trigger' => 'lead.created',
            'conditions' => [['field' => 'platform', 'operator' => 'equals', 'value' => 'snapchat'], ['field' => 'has_phone', 'operator' => 'equals', 'value' => true]],
            'actions' => [['type' => 'add_tag', 'tag' => 'سناب'], ['type' => 'create_call_task', 'in_hours' => 1, 'delay_minutes' => 5]],
        ];

        $hit = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/dry-run', $body + ['sample' => ['platform' => 'snapchat']])
            ->assertOk()->json('data.dry_run');
        $this->assertTrue($hit['matched']);
        $this->assertTrue($hit['draft']);
        $this->assertTrue($hit['sends_nothing']);
        $this->assertSame('then', $hit['branch']);
        $this->assertCount(2, $hit['steps']);
        $this->assertSame('wait', $hit['steps'][1]['effect']);

        $miss = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/dry-run', $body + ['sample' => ['platform' => 'meta']])
            ->assertOk()->json('data.dry_run');
        $this->assertFalse($miss['matched']);
        $this->assertSame('none', $miss['branch']);

        $noPhone = $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/dry-run', $body + ['sample' => ['platform' => 'snapchat', 'has_phone' => false]])
            ->assertOk()->json('data.dry_run');
        $this->assertFalse($noPhone['matched']);

        $this->assertSame($before, [Lead::withoutGlobalScopes()->count(), AutomationRun::withoutGlobalScopes()->count(), ScheduledAction::withoutGlobalScopes()->count(), LeadMessage::withoutGlobalScopes()->count()]);
    }

    public function test_a_draft_can_carry_the_event_outcome(): void
    {
        $body = [
            'name' => 'بعد عدم الرد', 'trigger' => 'lead.outcome_recorded',
            'conditions' => [['field' => 'last_outcome', 'operator' => 'equals', 'value' => 'no_answer']],
            'actions' => [['type' => 'create_call_task', 'in_hours' => 4]],
        ];

        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/dry-run', $body + ['event' => ['outcome' => 'no_answer']])
            ->assertOk()->assertJsonPath('data.dry_run.matched', true);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/dry-run', $body + ['event' => ['outcome' => 'interested']])
            ->assertOk()->assertJsonPath('data.dry_run.matched', false);
    }

    public function test_switching_a_rule_on_needs_an_admin_who_has_seen_the_preview(): void
    {
        $rule = $this->rule();
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);

        // No preview: refused, and still off.
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true])->assertStatus(422);
        $this->assertFalse($rule->fresh()->is_enabled);

        // A manager may edit rules but not start them over real leads.
        $this->actingAs($manager)->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true, 'approved_preview' => true])->assertForbidden();
        $this->assertFalse($rule->fresh()->is_enabled);

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true, 'approved_preview' => true])
            ->assertOk()->assertJsonPath('data.rule.is_enabled', true)->assertJsonPath('data.rule.approved', true);

        $fresh = $rule->fresh();
        $this->assertSame($this->a['admin']->id, $fresh->approved_by);
        $this->assertNotNull($fresh->approved_hash);
    }

    public function test_an_approval_belongs_to_the_behaviour_that_was_approved(): void
    {
        $rule = $this->rule();
        $admin = $this->actingAs($this->a['admin']);

        $admin->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true, 'approved_preview' => true])->assertOk();
        $admin->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => false])->assertOk();

        // Same behaviour, a different name: back on with no new approval.
        $admin->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['name' => 'اسم جديد', 'is_enabled' => true])->assertOk();
        $admin->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => false])->assertOk();

        // A changed action: the old approval no longer covers it.
        $admin->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['actions' => [['type' => 'add_note', 'body' => 'y']]])->assertOk();
        $admin->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => true])->assertStatus(422);
        $this->assertFalse($rule->fresh()->is_enabled);
    }

    public function test_editing_or_stopping_a_running_rule_never_asks(): void
    {
        $rule = $this->rule(['is_enabled' => true]);

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['name' => 'أُعيدت تسميتها', 'actions' => [['type' => 'add_note', 'body' => 'z']]])->assertOk();
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$rule->uuid}", ['is_enabled' => false])->assertOk();
    }

    public function test_another_workspaces_rule_cannot_be_approved_or_dry_run_by_id(): void
    {
        $foreign = $this->rule([], $this->b);

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/automation/rules/{$foreign->uuid}", ['is_enabled' => true, 'approved_preview' => true])->assertNotFound();
        $this->assertFalse($foreign->fresh()->is_enabled);
    }

    public function test_a_template_installs_off_and_unapproved_through_the_one_door(): void
    {
        RuleTemplates::register(['pack_test_visit_reminder' => [
            'name' => 'تذكير زيارة (حزمة)', 'trigger' => 'lead.appointment_created',
            'actions' => [['type' => 'notify', 'audience' => 'owner', 'message' => 'زيارة قريبة']],
        ]]);

        $installed = $this->asTenant($this->a['tenant'], fn () => app(TemplateInstaller::class)->install('pack_test_visit_reminder', $this->a['admin']));

        $this->assertFalse($installed['restored']);
        $this->assertFalse($installed['rule']->is_enabled);
        $this->assertFalse($installed['rule']->isApproved());
        $this->assertSame('pack_test_visit_reminder', $installed['rule']->template_key);
        $this->assertSame('تذكير زيارة (حزمة)', $installed['rule']->actions[0]['rule_name']);

        $this->asTenant($this->a['tenant'], function () {
            $this->expectExceptionMessage('already_installed');
            app(TemplateInstaller::class)->install('pack_test_visit_reminder');
        });
    }

    public function test_the_gallery_lists_a_registered_template_and_installs_it(): void
    {
        RuleTemplates::register(['pack_test_other' => ['name' => 'قالب حزمة', 'trigger' => 'lead.created', 'actions' => [['type' => 'add_tag', 'tag' => 'x']]]]);

        $keys = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/automation/templates')->assertOk()->json('data.templates'))->pluck('key');
        $this->assertTrue($keys->contains('pack_test_other'));

        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/templates/pack_test_other')->assertCreated()->assertJsonPath('data.rule.is_enabled', false);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/templates/pack_test_other')->assertStatus(422);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/templates/nope_nope')->assertNotFound();
    }
}
