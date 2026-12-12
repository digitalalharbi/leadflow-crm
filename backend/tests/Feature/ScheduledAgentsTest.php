<?php

namespace Tests\Feature;

use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An agent a workspace writes: runs on its timetable, over the leads its conditions pick, once per repeat window. */
class ScheduledAgentsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        // 09:05 in Riyadh.
        $this->travelTo('2026-12-13 06:05:00');
        $this->t = $this->provisionTenant('Agents Co');
    }

    private function lead(array $with = [], ?array $tenant = null): Lead
    {
        $tenant ??= $this->t;

        return $this->asTenant($tenant['tenant'], fn () => Lead::create($with + [
            'full_name' => 'سالم', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new', 'city' => 'الرياض',
        ]));
    }

    private function payload(array $with = []): array
    {
        return $with + [
            'name' => 'وكيل الرياض', 'trigger' => 'lead.schedule', 'is_enabled' => true,
            'schedule' => ['frequency' => 'daily', 'hour' => 9, 'repeat_after_days' => 2],
            'conditions' => [['field' => 'city', 'operator' => 'equals', 'value' => 'الرياض']],
            'actions' => [['type' => 'add_tag', 'tag' => 'follow']],
        ];
    }

    private function agent(array $with = []): string
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/automation/rules', $this->payload($with))
            ->assertCreated()->json('data.rule.id');
    }

    private function tick(): void
    {
        $this->artisan('leadflow:run-scheduled-rules')->assertSuccessful();
    }

    private function tags(Lead $lead): array
    {
        return (array) Lead::withoutGlobalScopes()->findOrFail($lead->id)->tags;
    }

    public function test_it_acts_at_its_hour_on_matching_open_leads_of_its_own_workspace(): void
    {
        $match = $this->lead();
        $elsewhere = $this->lead(['city' => 'جدة']);
        $closed = $this->lead(['status' => 'won']);
        $other = $this->provisionTenant('Other Co');
        $foreign = $this->lead([], $other);
        $this->agent();

        $this->tick();

        $this->assertContains('follow', $this->tags($match));
        $this->assertNotContains('follow', $this->tags($elsewhere));
        $this->assertNotContains('follow', $this->tags($closed));
        $this->assertNotContains('follow', $this->tags($foreign));
    }

    public function test_it_does_not_run_before_its_hour_or_while_switched_off(): void
    {
        $lead = $this->lead();
        $this->agent(['schedule' => ['frequency' => 'daily', 'hour' => 14]]);
        $this->agent(['is_enabled' => false]);

        $this->tick();

        $this->assertSame([], $this->tags($lead));
    }

    public function test_a_lead_is_left_alone_until_the_repeat_window_passes(): void
    {
        $this->lead();
        $this->agent(['mode' => 'recommend']);
        $waiting = fn () => AutomationActionLog::withoutGlobalScopes()->where('result', AutomationActionLog::NEEDS_HUMAN)->count();

        $this->tick();
        $this->tick();
        $this->assertSame(1, $waiting(), 'the same turn does not run twice');

        $this->travel(1)->days();
        $this->tick();
        $this->assertSame(1, $waiting(), 'still inside the two days');

        $this->travel(1)->days();
        $this->tick();
        $this->assertSame(2, $waiting());
    }

    public function test_an_agent_must_say_which_leads_and_when(): void
    {
        $this->actingAs($this->t['admin']);

        $this->postJson('/api/v1/automation/rules', $this->payload(['conditions' => []]))->assertStatus(422);
        $this->postJson('/api/v1/automation/rules', $this->payload(['schedule' => null]))->assertStatus(422);
        $this->postJson('/api/v1/automation/rules', $this->payload(['else_actions' => [['type' => 'add_tag', 'tag' => 'x']]]))->assertStatus(422);
        $this->assertSame(0, AutomationRule::withoutGlobalScopes()->where('trigger', 'lead.schedule')->count());
    }
}
