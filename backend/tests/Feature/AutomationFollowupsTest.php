<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationEngine;
use App\Domain\Automation\RuleDailyCap;
use App\Enums\Role;
use App\Events\LeadCreated;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Managers hear once when a rule spends its daily allowance, and the history leaves as a spreadsheet that cannot run
 * a lead's name as a formula. Another workspace's rows, rules and managers never appear in either.
 */
class AutomationFollowupsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Followups Co');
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

    private function fire(Lead $lead, ?array $tenant = null): void
    {
        $this->asTenant(($tenant ?? $this->t)['tenant'], fn () => app(AutomationEngine::class)->handle(new LeadCreated($lead)));
    }

    private function capAlerts($user)
    {
        return $user->fresh()->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? null) === 'rule_daily_cap');
    }

    public function test_managers_are_told_once_when_a_rule_reaches_its_cap_with_a_link_to_it(): void
    {
        $rule = $this->rule(['daily_action_cap' => 2]);
        $manager = $this->makeUser($this->t['tenant'], Role::Manager);
        $rep = $this->makeUser($this->t['tenant']);

        $this->fire($this->lead());
        $this->assertCount(0, $this->capAlerts($this->t['admin']), 'one action of two: nothing to say yet');

        $this->fire($this->lead());
        // The second action used the allowance up, which is the moment to say so; the next two are only written down.
        $this->fire($this->lead());
        $this->fire($this->lead());

        foreach ([$this->t['admin'], $manager] as $person) {
            $alerts = $this->capAlerts($person);
            $this->assertCount(1, $alerts, 'once per rule per day, however many steps were held back');
            $this->assertSame('/automation?tab=history&rule='.$rule->uuid, $alerts->first()->data['link']);
            $this->assertStringContainsString('ملاحظة للجدد', $alerts->first()->data['body']);
        }

        $this->assertCount(0, $this->capAlerts($rep), 'a rep is not a manager');
    }

    public function test_a_rule_without_a_cap_and_a_rule_below_it_send_nothing(): void
    {
        $this->rule();
        $this->rule(['name' => 'بسقف بعيد', 'daily_action_cap' => 50]);

        foreach (range(1, 3) as $i) {
            $this->fire($this->lead());
        }

        $this->assertCount(0, $this->capAlerts($this->t['admin']));
    }

    public function test_the_next_day_gets_its_own_alert(): void
    {
        $rule = $this->rule(['daily_action_cap' => 1]);
        $this->fire($this->lead());
        $this->assertCount(1, $this->capAlerts($this->t['admin']));

        $this->travel(1)->day();
        $this->asTenant($this->t['tenant'], fn () => AutomationActionLog::where('automation_rule_id', $rule->id)->update(['happened_at' => now()->subHours(30)]));
        $this->fire($this->lead());

        $this->assertCount(2, $this->capAlerts($this->t['admin']));
    }

    public function test_another_workspaces_cap_never_reaches_my_managers(): void
    {
        $other = $this->provisionTenant('Other Co');
        $this->withoutJourney($other['tenant']);
        $this->rule(['daily_action_cap' => 1], $other);

        $this->fire($this->lead([], $other), $other);

        $this->assertCount(1, $this->capAlerts($other['admin']));
        $this->assertCount(0, $this->capAlerts($this->t['admin']));
    }

    public function test_the_history_exports_as_csv_with_every_try_and_neutralises_formulas(): void
    {
        $rule = $this->rule();
        $lead = $this->lead(['full_name' => '=HYPERLINK("http://x.test")']);

        $this->asTenant($this->t['tenant'], fn () => AutomationActionLog::create([
            'lead_id' => $lead->id, 'automation_rule_id' => $rule->id, 'rule_name' => $rule->name, 'action_type' => 'send_whatsapp', 'channel' => 'whatsapp',
            'mode' => 'auto', 'result' => 'failed', 'happened_at' => now(), 'description' => 'provider error 500', 'attempts' => 2, 'failure_group' => 'provider_error',
            'attempt_trail' => [['attempt' => 1, 'at' => '2026-12-23T09:00:00+00:00', 'group' => 'rate_limited']],
        ]));

        $response = $this->actingAs($this->t['admin'])->get('/api/v1/automation/history/export?result=failed')->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $csv = $response->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv, 'a lead name that is a formula is written as text');
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringContainsString('provider_error', $csv);
        $this->assertStringContainsString('#1 2026-12-23T09:00:00+00:00 rate_limited', $csv);

        $filtered = $this->actingAs($this->t['admin'])->get('/api/v1/automation/history/export?result=completed')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('provider_error', $filtered);
    }

    public function test_the_export_never_carries_another_workspaces_rows_and_follows_a_reps_visibility(): void
    {
        $other = $this->provisionTenant('Other Co');
        $this->withoutJourney($other['tenant']);
        $theirRule = $this->rule(['name' => 'قاعدتهم السرية'], $other);
        $theirLead = $this->lead(['full_name' => 'عميلهم'], $other);
        $this->asTenant($other['tenant'], fn () => AutomationActionLog::create([
            'lead_id' => $theirLead->id, 'automation_rule_id' => $theirRule->id, 'rule_name' => $theirRule->name, 'action_type' => 'add_note', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now(),
        ]));

        $mine = $this->rule();
        $myLead = $this->lead(['full_name' => 'عميلي']);
        $this->asTenant($this->t['tenant'], fn () => AutomationActionLog::create([
            'lead_id' => $myLead->id, 'automation_rule_id' => $mine->id, 'rule_name' => $mine->name, 'action_type' => 'add_note', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now(),
        ]));

        $csv = $this->actingAs($this->t['admin'])->get('/api/v1/automation/history/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('عميلي', $csv);
        $this->assertStringNotContainsString('عميلهم', $csv);
        $this->assertStringNotContainsString('قاعدتهم السرية', $csv);

        // Their rule's id in my request narrows to nothing: it does not exist here.
        $narrow = $this->actingAs($this->t['admin'])->get("/api/v1/automation/history/export?rule={$theirRule->uuid}")->assertOk()->streamedContent();
        $this->assertStringNotContainsString('عميلهم', $narrow);
        $this->assertStringNotContainsString('عميلي', $narrow);

        $rep = $this->makeUser($this->t['tenant']);
        $repCsv = $this->actingAs($rep)->get('/api/v1/automation/history/export');
        // A rep gets exactly what the screen gives them: refused, or only the leads that are theirs. Never the workspace's.
        $this->assertSame($this->actingAs($rep)->getJson('/api/v1/automation/history')->getStatusCode(), $repCsv->getStatusCode());
        $this->assertStringNotContainsString('عميلي', $repCsv->getStatusCode() === 200 ? $repCsv->streamedContent() : '');
    }

    public function test_the_cap_state_helper_still_reads_the_same(): void
    {
        $rule = $this->rule(['daily_action_cap' => 3]);
        $this->fire($this->lead());

        $this->asTenant($this->t['tenant'], fn () => $this->assertSame(['cap' => 3, 'used' => 1, 'left' => 2], RuleDailyCap::state($rule->fresh())));
    }
}
