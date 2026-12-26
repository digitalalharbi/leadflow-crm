<?php

namespace Tests\Feature;

use App\Models\AutomationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rules that get in each other's way are named before a customer meets the result.
 *
 * Isolation: two workspaces each hold rules; each sees only its own, by name and by count.
 */
class AutomationRuleConflictsTest extends TestCase
{
    use RefreshDatabase;

    private function rule(array $t, string $name, array $over = []): AutomationRule
    {
        return $this->asTenant($t['tenant'], fn () => AutomationRule::create(array_merge([
            'name' => $name, 'trigger' => 'lead.created', 'is_enabled' => true, 'priority' => 100,
            'conditions' => [], 'condition_match' => 'all',
            'actions' => [['type' => 'send_whatsapp']],
        ], $over)));
    }

    private function conflicts(array $t): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/automation/conflicts')->assertOk()->json('data.conflicts');
    }

    public function test_two_live_rules_writing_on_one_channel_to_the_same_audience_are_reported(): void
    {
        $t = $this->provisionTenant('Conflicts Co');
        $this->rule($t, 'ترحيب أول');
        $this->rule($t, 'ترحيب ثانٍ');

        $found = $this->conflicts($t);

        $this->assertCount(1, $found);
        $this->assertSame('duplicate_message', $found[0]['kind']);
        $this->assertSame('whatsapp', $found[0]['channel']);
        $this->assertSame('same_audience', $found[0]['audience']);
        $this->assertEqualsCanonicalizing(['ترحيب أول', 'ترحيب ثانٍ'], array_column($found[0]['rules'], 'name'));
    }

    public function test_what_cannot_collide_is_not_reported(): void
    {
        $t = $this->provisionTenant('No Clash Co');
        $this->rule($t, 'واتساب');
        $this->rule($t, 'بريد', ['actions' => [['type' => 'send_email']]]);
        $this->rule($t, 'بعد يومين', ['actions' => [['type' => 'send_whatsapp', 'delay_minutes' => 2880]]]);
        $this->rule($t, 'مشروع أ', ['trigger' => 'lead.updated', 'conditions' => [['field' => 'project_id', 'operator' => 'equals', 'value' => 'aaa']]]);
        $this->rule($t, 'مشروع ب', ['trigger' => 'lead.updated', 'conditions' => [['field' => 'project_id', 'operator' => 'equals', 'value' => 'bbb']]]);
        $this->rule($t, 'متوقفة', ['is_enabled' => false]);

        $this->assertSame([], $this->conflicts($t));
    }

    public function test_competing_owners_stages_and_a_rule_that_stops_the_rest_are_named(): void
    {
        $t = $this->provisionTenant('Kinds Co');
        $this->rule($t, 'أسند أ', ['trigger' => 'lead.updated', 'actions' => [['type' => 'assign', 'strategy' => 'round_robin']], 'stops_processing' => true, 'priority' => 1]);
        $this->rule($t, 'أسند ب', ['trigger' => 'lead.updated', 'actions' => [['type' => 'assign', 'strategy' => 'least_loaded']]]);
        $this->rule($t, 'مرحلة أ', ['trigger' => 'lead.stage', 'actions' => [['type' => 'change_stage', 'status' => 'contacted']]]);
        $this->rule($t, 'مرحلة ب', ['trigger' => 'lead.stage', 'actions' => [['type' => 'change_stage', 'status' => 'qualified']]]);

        $kinds = array_column($this->conflicts($t), 'kind');

        $this->assertContains('competing_assign', $kinds);
        $this->assertContains('shadowed', $kinds);
        $this->assertContains('competing_stage', $kinds);
    }

    public function test_the_rules_list_carries_each_rules_own_conflicts_and_workspaces_stay_apart(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $b = $this->provisionTenant('Beta Co');
        $this->rule($a, 'ألفا ١');
        $this->rule($a, 'ألفا ٢');
        $this->rule($b, 'بيتا الوحيدة');

        $list = $this->actingAs($a['admin'])->getJson('/api/v1/automation/rules')->assertOk()->json('data.rules');
        $mine = array_values(array_filter($list, fn ($r) => str_starts_with($r['name'], 'ألفا')));
        $this->assertCount(2, $mine);
        $this->assertSame('duplicate_message', $mine[0]['conflicts'][0]['kind']);

        $this->assertSame([], $this->conflicts($b));
        $beta = $this->actingAs($b['admin'])->getJson('/api/v1/automation/rules')->json('data.rules');
        $this->assertSame([], array_values(array_filter(array_column($beta, 'conflicts'))));
        $this->assertStringNotContainsString('ألفا', json_encode($beta, JSON_UNESCAPED_UNICODE));
    }
}
