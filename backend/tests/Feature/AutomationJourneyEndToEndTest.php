<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Automation\RuleTemplates;
use App\Domain\Privacy\SuppressionList;
use App\Enums\ActivityType;
use App\Enums\IntegrationProvider;
use App\Events\LeadSignal;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationRule;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\ScheduledAction;
use App\Models\TenantSetting;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The journey from intake to hand-off, with fake providers only: the WhatsApp Graph API is an HTTP fake, mail is
 * faked and the waiting steps are queued but never really delayed. Nothing here can reach a real customer.
 *
 * Proves, in one place: consent and opt-out are respected, the daily cap holds, a person taking over stops the
 * machine, a repeat signal sends nothing twice, and one workspace's rules and numbers never touch another's.
 */
class AutomationJourneyEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        // Midday in Riyadh: outside quiet hours, so what is tested is the journey and not the clock.
        Carbon::setTestNow('2026-12-20 09:00:00');
        Mail::fake();
        Queue::fake([RunScheduledAction::class]);
        config(['leadflow_mail.provider' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.username' => 'user']);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);

        $this->a = $this->provisionTenant('Journey A');
        $this->b = $this->provisionTenant('Journey B');
        $this->connectWhatsapp($this->a['tenant']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function connectWhatsapp($tenant): void
    {
        $this->asTenant($tenant, function () {
            Integration::create([
                'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED,
                'config' => ['phone_number_id' => '1555000'.random_int(100, 999)],
                'credentials' => ['access_token' => 'token', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
            ]);

            foreach (['welcome', 'reminder', 'qualification', 'nurture'] as $purpose) {
                MessageTemplate::where('channel', 'whatsapp')->where('purpose', $purpose)
                    ->update(['meta_template_name' => "{$purpose}_v1", 'meta_language' => 'ar', 'meta_parameters' => []]);
            }
        });
    }

    private function arrive(array $t, array $data = []): Lead
    {
        $result = app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray(IntegrationProvider::GoogleSheets, $data + [
            'full_name' => 'عميل تجريبي', 'phone' => '+966551230001', 'email' => 'one@example.com', 'platform' => 'meta',
        ]));

        return $this->asTenant($t['tenant'], fn () => $result->lead->fresh());
    }

    private function outbound(array $t, Lead $lead, ?string $channel = null)
    {
        return $this->asTenant($t['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->where('direction', 'outbound')
            ->when($channel, fn ($q) => $q->where('channel', $channel))->get());
    }

    private function pending(Lead $lead)
    {
        return ScheduledAction::withoutGlobalScopes()->where('lead_id', $lead->id)->where('status', ScheduledAction::PENDING)->get();
    }

    public function test_a_new_lead_gets_the_first_reply_and_the_rest_of_the_journey_is_queued_not_sent(): void
    {
        $lead = $this->arrive($this->a);

        $this->assertGreaterThan(0, $this->outbound($this->a, $lead)->count(), 'The first reply went out through the fake providers.');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
        // The reminder, nurture and hand-off wait their turn; they are not sent on arrival.
        $this->assertGreaterThan(0, $this->pending($lead)->count());
    }

    public function test_the_same_signal_twice_sends_nothing_twice(): void
    {
        $lead = $this->arrive($this->a);
        $before = $this->outbound($this->a, $lead)->count();

        $this->asTenant($this->a['tenant'], fn () => LeadSignal::dispatch($lead->fresh(), 'lead.created'));

        $this->assertSame($before, $this->outbound($this->a, $lead)->count(), 'A repeat of lead.created must not message the customer again.');
    }

    public function test_an_opted_out_lead_is_never_messaged_on_the_channel_it_left(): void
    {
        // The workspace's suppression list is how a stop word, an unsubscribe or a bounce is remembered across leads.
        $list = app(SuppressionList::class);
        $list->add($this->a['tenant']->id, 'phone', '+966551230002', 'opt_out');
        $list->add($this->a['tenant']->id, 'email', 'optout@example.com', 'opt_out');

        $lead = $this->arrive($this->a, ['phone' => '+966551230002', 'email' => 'optout@example.com']);
        $this->assertNotNull($this->asTenant($this->a['tenant'], fn () => $lead->fresh()->whatsapp_opt_out_at));

        $this->assertSame(0, $this->outbound($this->a, $lead)->count(), 'No automated message reaches a customer who opted out of both channels.');
    }

    public function test_the_daily_cap_defers_further_automated_messages(): void
    {
        $this->asTenant($this->a['tenant'], fn () => TenantSetting::query()->update(['max_contacts_per_day' => 1]));

        $lead = $this->arrive($this->a, ['phone' => '+966551230003', 'email' => 'cap@example.com']);

        $this->assertLessThanOrEqual(1, $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->where('direction', 'outbound')->whereNull('user_id')->count()));
    }

    public function test_a_person_taking_over_cancels_the_waiting_steps_and_stops_the_machine(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '+966551230004', 'email' => 'human@example.com']);
        $this->assertGreaterThan(0, $this->pending($lead)->count());

        $this->asTenant($this->a['tenant'], fn () => app(ActivityLogger::class)->log($lead->fresh(), ActivityType::Called, $this->a['admin'], 'اتصل المندوب'));

        $this->assertSame(0, $this->pending($lead)->count(), 'Every waiting step is cancelled the moment a person calls.');
        $this->assertSame(Lead::AUTOMATION_HANDED_OFF, $this->asTenant($this->a['tenant'], fn () => $lead->fresh()->automation_state));
    }

    public function test_another_workspace_neither_sends_nor_sees_these_numbers(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '+966551230005', 'email' => 'iso@example.com']);
        $this->assertGreaterThan(0, $this->outbound($this->a, $lead)->count());

        // B has no WhatsApp connected and its own rules: its lead is never messaged by A's channel.
        $other = $this->arrive($this->b, ['phone' => '+966551230006', 'email' => 'iso-b@example.com']);
        $this->assertSame(0, $this->outbound($this->b, $other, 'whatsapp')->count());

        $summary = $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/summary?days=30')->assertOk()->json('data');
        $this->assertSame(0, $summary['cards']['auto_contacted']['value'], 'B never sees A\'s automated contacts.');

        $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/history')->assertOk()
            ->assertJsonMissing(['full_name' => 'عميل تجريبي']);
    }

    public function test_the_journey_templates_install_switched_off_and_the_recommend_one_is_marked(): void
    {
        foreach (['intake_complete_contact', 'no_reply_cadence_day1', 'no_reply_cadence_day3', 'stage_on_reply', 'stage_on_appointment', 'agent_waiting_for_person', 'agent_dormant_revival'] as $key) {
            $this->assertTrue(RuleTemplates::has($key), $key);
            $this->actingAs($this->a['admin'])->postJson("/api/v1/automation/templates/{$key}")->assertCreated()
                ->assertJsonPath('data.rule.is_enabled', false);
        }

        $revival = $this->asTenant($this->a['tenant'], fn () => AutomationRule::where('template_key', 'agent_dormant_revival')->first());
        $this->assertSame(AutomationRule::MODE_RECOMMEND, $revival->mode, 'Dormant revival waits for a person to approve each message.');
        $this->assertFalse((bool) $revival->is_enabled);

        // Nothing in the gallery is ever on for a workspace that has not switched it on.
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => AutomationRule::whereIn('template_key', ['stage_on_reply', 'agent_waiting_for_person'])->where('is_enabled', true)->count()));
    }

    public function test_the_catalogue_endpoints_are_cacheable_and_answer_not_modified(): void
    {
        $first = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/schema')->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('max-age=300', (string) $first->headers->get('Cache-Control'));

        $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/schema', ['If-None-Match' => $etag])->assertStatus(304);
        $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/templates')->assertOk()->assertHeader('ETag');
    }

    public function test_the_health_ring_cannot_read_full_when_sends_failed(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '+966551230007', 'email' => 'fail@example.com']);
        $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->where('direction', 'outbound')->whereNull('user_id')->update(['status' => 'failed']));

        $health = $this->actingAs($this->a['admin'])->getJson('/api/v1/dashboard/home')->assertOk()->json('data.automation_health');

        $this->assertNotNull($health);
        $this->assertLessThan(100.0, (float) $health['health_pct'], 'Failed sends count against the ring.');
    }

    public function test_the_workload_is_a_dash_without_data_and_an_estimate_with_it(): void
    {
        $empty = $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/summary?days=7')->assertOk()->json('data.workload');
        $this->assertNull($empty['share']);
        $this->assertNull($empty['estimated_minutes']);
        $this->assertTrue($empty['estimate']);

        $this->arrive($this->a, ['phone' => '+966551230008', 'email' => 'w@example.com']);
        $full = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/summary?days=7')->assertOk()->json('data.workload');
        $this->assertTrue($full['estimate']);
    }
}
