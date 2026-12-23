<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Domain\Automation\AutomationEngine;
use App\Events\LeadCreated;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\ScheduledAction;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A rule's own daily ceiling, enforced on the server; and a dry run of one rule on one lead that
 * shows what held and what would happen, and sends nothing. Another workspace's rule or lead is a 404.
 */
class AutomationRuleCapAndDryRunTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Cap Co');
        $this->withoutJourney($this->t['tenant']);
    }

    private function rule(array $attributes = [], ?array $tenant = null): AutomationRule
    {
        return $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => AutomationRule::create(array_merge([
            'name' => 'ملاحظة للجدد', 'trigger' => 'lead.created', 'conditions' => [],
            'actions' => [['type' => 'add_note', 'body' => 'تمت المراجعة']],
        ], $attributes)));
    }

    private function lead(array $attributes = [], ?array $tenant = null): Lead
    {
        return $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'سعد', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'score' => 80,
        ], $attributes)));
    }

    public function test_the_cap_is_saved_and_returned_and_can_be_lifted(): void
    {
        $id = $this->actingAs($this->t['admin'])->postJson('/api/v1/automation/rules', [
            'name' => 'قاعدة', 'trigger' => 'lead.created', 'conditions' => [],
            'actions' => [['type' => 'add_note', 'body' => 'x']], 'daily_action_cap' => 25,
        ])->assertCreated()->assertJsonPath('data.rule.daily_action_cap', 25)->json('data.rule.id');

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/automation/rules/{$id}", ['daily_action_cap' => 0])->assertStatus(422);
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/automation/rules/{$id}", ['daily_action_cap' => null])
            ->assertOk()->assertJsonPath('data.rule.daily_action_cap', null);
    }

    public function test_a_rule_stops_at_its_cap_and_writes_down_what_it_did_not_do(): void
    {
        $rule = $this->rule(['daily_action_cap' => 2]);
        $engine = app(AutomationEngine::class);

        foreach (range(1, 4) as $i) {
            $lead = $this->lead();
            $this->asTenant($this->t['tenant'], fn () => $engine->handle(new LeadCreated($lead)));
        }

        $this->asTenant($this->t['tenant'], function () use ($rule) {
            $this->assertSame(2, AutomationActionLog::where('automation_rule_id', $rule->id)->where('result', AutomationActionLog::COMPLETED)->count());
            $this->assertSame(2, AutomationActionLog::where('automation_rule_id', $rule->id)->where('result', AutomationActionLog::SKIPPED)->count());
        });

        $row = $this->actingAs($this->t['admin'])->getJson('/api/v1/automation/rules')->assertOk()->json('data.rules.0');
        $this->assertSame(['cap' => 2, 'used' => 2, 'left' => 0], $row['cap_today']);
    }

    public function test_a_rule_without_a_cap_is_not_limited(): void
    {
        $rule = $this->rule();
        $engine = app(AutomationEngine::class);

        foreach (range(1, 4) as $i) {
            $lead = $this->lead();
            $this->asTenant($this->t['tenant'], fn () => $engine->handle(new LeadCreated($lead)));
        }

        $this->asTenant($this->t['tenant'], fn () => $this->assertSame(4, AutomationActionLog::where('automation_rule_id', $rule->id)->where('result', AutomationActionLog::COMPLETED)->count()));
    }

    public function test_a_waiting_step_is_judged_against_the_cap_when_it_falls_due(): void
    {
        Queue::fake([RunScheduledAction::class]);
        $rule = $this->rule(['daily_action_cap' => 1]);
        $lead = $this->lead();

        $scheduled = $this->asTenant($this->t['tenant'], function () use ($rule, $lead) {
            AutomationActionLog::create(['lead_id' => $lead->id, 'automation_rule_id' => $rule->id, 'rule_name' => $rule->name, 'action_type' => 'add_note', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()]);
            $s = ScheduledAction::create(['lead_id' => $lead->id, 'automation_rule_id' => $rule->id, 'rule_name' => $rule->name, 'action' => ['type' => 'add_note', 'body' => 'لاحقًا'], 'run_at' => now()->subMinute(), 'status' => ScheduledAction::PENDING]);
            AutomationActionLog::create(['lead_id' => $lead->id, 'automation_rule_id' => $rule->id, 'scheduled_action_id' => $s->id, 'rule_name' => $rule->name, 'action_type' => 'add_note', 'mode' => 'auto', 'result' => 'waiting', 'happened_at' => now()]);

            return $s;
        });

        (new RunScheduledAction($scheduled->id))->handle(app(ActionExecutor::class), app(TenantContext::class));

        $this->assertSame(ScheduledAction::CANCELLED, $scheduled->fresh()->status);
    }

    public function test_the_dry_run_reports_each_condition_and_each_action_and_changes_nothing(): void
    {
        $rule = $this->rule([
            'conditions' => [['field' => 'score', 'operator' => 'greater_than', 'value' => 50], ['field' => 'city', 'operator' => 'equals', 'value' => 'جدة']],
            'actions' => [['type' => 'add_tag', 'tag' => 'مهم'], ['type' => 'add_note', 'body' => 'x', 'delay_minutes' => 60]],
        ]);
        $lead = $this->lead(['city' => 'الرياض']);

        $before = [LeadMessage::withoutGlobalScopes()->count(), AutomationActionLog::withoutGlobalScopes()->count(), ScheduledAction::withoutGlobalScopes()->count()];

        $r = $this->actingAs($this->t['admin'])->getJson("/api/v1/automation/rules/{$rule->uuid}/dry-run/{$lead->uuid}")
            ->assertOk()->json('data.dry_run');

        $this->assertFalse($r['matched']);
        $this->assertSame('none', $r['branch']);
        $this->assertSame([true, false], array_column($r['conditions'], 'passed'));
        $this->assertTrue($r['sends_nothing']);

        $this->rule(['name' => 'متطابقة', 'actions' => [['type' => 'add_tag', 'tag' => 'مهم'], ['type' => 'add_note', 'body' => 'x', 'delay_minutes' => 60]]]);
        $ok = $this->asTenant($this->t['tenant'], fn () => AutomationRule::where('name', 'متطابقة')->first());
        $r = $this->actingAs($this->t['admin'])->getJson("/api/v1/automation/rules/{$ok->uuid}/dry-run/{$lead->uuid}")->json('data.dry_run');
        $this->assertTrue($r['matched']);
        $this->assertSame(['run', 'wait'], array_column($r['steps'], 'effect'));

        $this->assertSame($before, [LeadMessage::withoutGlobalScopes()->count(), AutomationActionLog::withoutGlobalScopes()->count(), ScheduledAction::withoutGlobalScopes()->count()]);
    }

    public function test_the_dry_run_of_a_monitor_rule_says_it_only_writes_down(): void
    {
        $rule = $this->rule(['mode' => 'monitor']);
        $lead = $this->lead();

        $r = $this->actingAs($this->t['admin'])->getJson("/api/v1/automation/rules/{$rule->uuid}/dry-run/{$lead->uuid}")->json('data.dry_run');

        $this->assertSame(['log_only'], array_column($r['steps'], 'effect'));
    }

    public function test_one_workspace_cannot_dry_run_against_another_workspaces_rule_or_lead(): void
    {
        $other = $this->provisionTenant('Other Co');
        $this->withoutJourney($other['tenant']);
        $mine = $this->rule();
        $myLead = $this->lead();
        $theirRule = $this->rule(['name' => 'قاعدتهم'], $other);
        $theirLead = $this->lead([], $other);

        // Their lead through my rule, and my lead through their rule: both are not found, never forbidden.
        $this->actingAs($this->t['admin'])->getJson("/api/v1/automation/rules/{$mine->uuid}/dry-run/{$theirLead->uuid}")->assertNotFound();
        $this->actingAs($this->t['admin'])->getJson("/api/v1/automation/rules/{$theirRule->uuid}/dry-run/{$myLead->uuid}")->assertNotFound();
        $this->actingAs($other['admin'])->getJson("/api/v1/automation/rules/{$mine->uuid}/dry-run/{$theirLead->uuid}")->assertNotFound();

        // Nor can a rule of theirs be read or capped from here.
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/automation/rules/{$theirRule->uuid}", ['daily_action_cap' => 5])->assertNotFound();
        $rules = $this->actingAs($this->t['admin'])->getJson('/api/v1/automation/rules')->json('data.rules');
        $this->assertNotContains('قاعدتهم', array_column($rules, 'name'));
    }

    public function test_a_rep_cannot_dry_run_on_a_lead_that_is_not_theirs(): void
    {
        $rule = $this->rule();
        $lead = $this->lead();
        $rep = $this->makeUser($this->t['tenant']);

        $this->actingAs($rep)->getJson("/api/v1/automation/rules/{$rule->uuid}/dry-run/{$lead->uuid}")->assertNotFound();
    }
}
