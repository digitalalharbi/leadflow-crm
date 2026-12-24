<?php

namespace Tests\Feature;

use App\Domain\Automation\RuleTemplates;
use App\Events\LeadSignal;
use App\Models\AutomationRule;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** The real-estate automation pack: eight templates, installed switched off, and a refusal that stops contact. */
class RealEstateAutomationPackTest extends TestCase
{
    use RefreshDatabase;

    private const PACK = [
        're_first_contact_task', 're_no_reply_followup', 're_qualified_suggest_visit', 're_visit_confirmed_reminder',
        're_after_visit_offer_followup', 're_no_show_reschedule', 're_stalled_escalate', 're_consent_revoked_stop',
    ];

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Pack Co');
        $this->withoutJourney($this->t['tenant']);
    }

    public function test_the_pack_has_its_eight_templates_and_every_one_installs_switched_off(): void
    {
        $listed = collect($this->actingAs($this->t['admin'])->getJson('/api/v1/automation/templates')->assertOk()->json('data.templates'))
            ->where('pack', 'real_estate')->pluck('key')->all();
        $this->assertEqualsCanonicalizing(self::PACK, $listed);

        foreach (self::PACK as $key) {
            $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/templates/{$key}")->assertCreated()->assertJsonPath('data.rule.is_enabled', false);
        }

        $this->assertSame(0, $this->asTenant($this->t['tenant'], fn () => AutomationRule::query()->whereIn('template_key', self::PACK)->where('is_enabled', true)->count()));
    }

    public function test_nothing_in_the_pack_sends_to_a_customer_on_its_own(): void
    {
        foreach (self::PACK as $key) {
            foreach (RuleTemplates::get($key)['actions'] as $action) {
                $this->assertNotContains($action['type'], ['send_whatsapp', 'send_email', 'share_file'], "{$key} must not message a customer unprompted");
            }
        }
    }

    public function test_a_refusal_on_either_channel_raises_the_consent_signal(): void
    {
        Event::fake([LeadSignal::class]);
        $lead = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'email' => 'x@example.com', 'phone_normalized' => '+9665514'.self::uniqueDigits(5), 'status' => 'contacted', 'assigned_to' => $this->t['admin']->id]));

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/whatsapp-opt-out", ['opted_out' => true])->assertOk();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/email-opt-out", ['opted_out' => true])->assertOk();
        Event::assertDispatchedTimes(LeadSignal::class, 2);
        Event::assertDispatched(LeadSignal::class, fn (LeadSignal $e) => $e->name() === 'lead.consent_revoked');

        // Re-enabling is not a refusal.
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/whatsapp-opt-out", ['opted_out' => false])->assertOk();
        Event::assertDispatchedTimes(LeadSignal::class, 2);
    }

    public function test_another_workspace_does_not_see_the_pack_as_installed(): void
    {
        $this->actingAs($this->t['admin'])->postJson('/api/v1/automation/templates/re_no_show_reschedule')->assertCreated();

        $other = $this->provisionTenant('Other Pack Co');
        $this->withoutJourney($other['tenant']);
        $theirs = collect($this->actingAs($other['admin'])->getJson('/api/v1/automation/templates')->json('data.templates'))->firstWhere('key', 're_no_show_reschedule');
        $this->assertFalse($theirs['installed']);
    }
}
