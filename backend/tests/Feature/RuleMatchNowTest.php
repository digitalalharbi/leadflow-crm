<?php

namespace Tests\Feature;

use App\Models\AutomationRule;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "How many leads does this rule match right now": one definition (RuleMatcher) behind the builder's live
 * strip, the rule cards and the Leads list the count opens. Read-only, and a workspace only ever counts its own.
 */
class RuleMatchNowTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'temperature' => 'cold',
        ], $attributes)));
    }

    private function rule(array $t, array $attributes = []): AutomationRule
    {
        return $this->asTenant($t['tenant'], fn () => AutomationRule::create(array_merge([
            'name' => 'الحارّين', 'trigger' => 'lead.created',
            'conditions' => [['field' => 'temperature', 'operator' => 'equals', 'value' => 'hot']],
            'actions' => [['type' => 'add_note', 'body' => 'x']],
        ], $attributes)));
    }

    private const HOT = [['field' => 'temperature', 'operator' => 'equals', 'value' => 'hot']];

    public function test_the_draft_count_matches_open_leads_only_and_sends_nothing(): void
    {
        $this->lead($this->a, ['temperature' => 'hot']);
        $this->lead($this->a, ['temperature' => 'hot']);
        $this->lead($this->a, ['temperature' => 'cold']);
        $this->lead($this->a, ['temperature' => 'hot', 'status' => 'lost']);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/match-preview', ['conditions' => self::HOT])
            ->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.scanned', 3)
            ->assertJsonPath('data.capped', false)
            ->assertJsonCount(2, 'data.examples');
    }

    public function test_a_bad_condition_is_refused_at_the_door(): void
    {
        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/match-preview', ['conditions' => [['field' => 'nope', 'operator' => 'equals', 'value' => 1]]])
            ->assertStatus(422);
    }

    public function test_tenant_a_never_counts_or_lists_tenant_b_leads_or_rules(): void
    {
        $this->lead($this->b, ['temperature' => 'hot']);
        $this->lead($this->b, ['temperature' => 'hot']);
        $mine = $this->lead($this->a, ['temperature' => 'hot']);
        $ruleB = $this->rule($this->b);
        $ruleA = $this->rule($this->a);

        // The draft count sees only A's one lead.
        $this->actingAs($this->a['admin'])->postJson('/api/v1/automation/match-preview', ['conditions' => self::HOT])
            ->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.examples.0.id', $mine->uuid);

        // The board lists only A's rule.
        $counts = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/match-counts')->assertOk();
        $counts->assertJsonPath("data.counts.{$ruleA->uuid}.count", 1);
        $this->assertArrayNotHasKey($ruleB->uuid, $counts->json('data.counts'));

        // B's rule id used on A's Leads list is an unknown rule: nothing, never B's leads.
        $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?rule_match='.$ruleB->uuid)
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_card_count_equals_the_list_it_opens(): void
    {
        foreach (range(1, 3) as $i) {
            $this->lead($this->a, ['temperature' => 'hot']);
        }
        $this->lead($this->a, ['temperature' => 'cold']);
        $rule = $this->rule($this->a);

        $count = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/match-counts')->json("data.counts.{$rule->uuid}.count");
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?rule_match='.$rule->uuid)->assertOk();

        $this->assertSame(3, $count);
        $this->assertSame($count, $list->json('meta.total') ?? count($list->json('data')));
    }

    public function test_a_salesperson_counts_only_their_own_leads(): void
    {
        $sales = $this->asTenant($this->a['tenant'], fn () => User::factory()->create(['tenant_id' => $this->a['tenant']->id, 'role' => 'sales']));
        $this->lead($this->a, ['temperature' => 'hot']);
        $this->lead($this->a, ['temperature' => 'hot', 'assigned_to' => $sales->id]);

        $this->actingAs($sales)->postJson('/api/v1/automation/match-preview', ['conditions' => self::HOT])->assertJsonPath('data.count', 1);
    }
}
