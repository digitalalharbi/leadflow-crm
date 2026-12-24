<?php

namespace Tests\Feature;

use App\Domain\Sequences\ContactSequenceEngine;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Jobs\ProcessWslaEvent;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\TrackingLink;
use App\Models\User;
use App\Models\WhatsappEvent;
use App\Models\WhatsappInboundMessage;
use App\Models\WslaEvent;
use App\Services\Whatsapp\Wsla\NormalizedWslaEvent;
use App\Services\Whatsapp\Wsla\WslaEventKind;
use App\Services\Whatsapp\Wsla\WslaEventParser;
use App\Services\Whatsapp\Wsla\WslaParserRegistry;
use App\Services\Whatsapp\Wsla\WslaPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeWslaParser;
use Tests\TestCase;

/**
 * WSLA's NORMALIZED-event pipeline, driven by a test-only parser and a test-only body shape. Nothing here says what WSLA really
 * sends: it proves that once a real parser exists, everything after it is already correct.
 *
 * Tenant isolation: `test_tenant_isolation_an_event_on_workspace_a_never_creates_or_attaches_to_workspace_b`
 * and `test_tenant_isolation_another_workspace_cannot_see_or_place_a_waiting_message`.
 */
class WslaPipelineTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+966551234567';

    private array $a;

    private array $b;

    private Integration $integration;

    private User $rep;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->provisionTenant('Pipe Alpha');
        $this->b = $this->provisionTenant('Pipe Beta');
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
        $this->integration = $this->connect($this->a['tenant'], 'A');
        $this->rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->manager = $this->a['admin'];
    }

    private function connect($tenant, string $tag): Integration
    {
        return $this->asTenant($tenant, fn () => Integration::create([
            'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => "wsla-token-{$tag}-0123456789ABCDEF", 'wsla_webhook_secret' => str_repeat($tag, 44)],
            'is_active' => true,
        ]));
    }

    private function lead($tenant = null, string $phone = self::PHONE, array $extra = []): Lead
    {
        return $this->asTenant($tenant ?? $this->a['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'عميل تجربة', 'phone' => '0551234567', 'phone_normalized' => $phone, 'assigned_to' => $this->rep->id,
        ], $extra)));
    }

    private function project(string $name, $tenant = null): Project
    {
        return $this->asTenant($tenant ?? $this->a['tenant'], fn () => Project::create(['name' => $name]));
    }

    private function in(string $id, string $body = 'أبغى تفاصيل', array $o = []): NormalizedWslaEvent
    {
        return new NormalizedWslaEvent(WslaEventKind::IncomingMessage, $id, $o['phone'] ?? '966551234567', $body, 'text', null, null, null, $o['reply_to'] ?? null, $o['referral'] ?? null, $o['test'] ?? false, $o['at'] ?? now()->timestamp);
    }

    private function receipt(string $id, string $state, ?int $at = null, array $o = []): NormalizedWslaEvent
    {
        return new NormalizedWslaEvent(WslaEventKind::StatusEvent, $id, '966551234567', null, 'text', $state, $o['code'] ?? null, $o['reason'] ?? null, null, null, false, $at ?? now()->timestamp);
    }

    private function feed(NormalizedWslaEvent $event, ?Integration $integration = null): string
    {
        return app(WslaPipeline::class)->handle($integration ?? $this->integration, $event);
    }

    private function outbound(Lead $lead, string $providerId, string $status = 'sent'): LeadMessage
    {
        return $this->asTenant($this->a['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => MessageDirection::Outbound, 'channel' => MessageChannel::Whatsapp, 'provider' => 'wsla',
            'provider_message_id' => $providerId, 'message_type' => 'text', 'body' => 'أهلاً', 'status' => $status, 'user_id' => $this->rep->id,
        ]));
    }

    private function inboundCount(Lead $lead): int
    {
        return $this->asTenant($this->a['tenant'], fn () => LeadMessage::query()->where('lead_id', $lead->id)->where('direction', 'inbound')->count());
    }

    private function rows(?string $outcome = null)
    {
        return $this->asTenant($this->a['tenant'], fn () => WslaEvent::query()->when($outcome, fn ($q) => $q->where('outcome', $outcome))->get());
    }

    // ------------------------------------------------ the empty registry

    public function test_with_no_parser_a_delivery_is_quarantined_and_touches_nothing(): void
    {
        Queue::fake();
        $lead = $this->lead();

        $this->assertFalse(app(WslaParserRegistry::class)->hasParsers());

        $this->postJson("/api/v1/integrations/wsla/webhook/{$this->integration->uuid}/".str_repeat('A', 44), ['t_kind' => 'in', 't_id' => 'x1', 't_phone' => '966551234567', 't_body' => 'hi'])->assertOk();

        Queue::assertNotPushed(ProcessWslaEvent::class);
        $this->assertSame('quarantined', $this->asTenant($this->a['tenant'], fn () => WhatsappEvent::query()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->value('outcome')));
        $this->assertSame(0, $this->inboundCount($lead));
        $this->assertCount(0, $this->rows());
        $this->assertSame(0, WhatsappInboundMessage::withoutGlobalScopes()->count());
    }

    public function test_the_registry_never_guesses_unknown_bodies_stay_unknown(): void
    {
        $registry = new WslaParserRegistry;
        $registry->register(new FakeWslaParser);

        $events = $registry->parse(['something' => 'else']);

        $this->assertCount(1, $events);
        $this->assertSame(WslaEventKind::Unknown, $events[0]->kind);
        $this->assertFalse($events[0]->isActionable());
        $this->assertSame('quarantined', $this->feed($events[0]));
    }

    public function test_a_parser_that_throws_is_skipped_not_a_500(): void
    {
        $registry = new WslaParserRegistry;
        $registry->register(new class implements WslaEventParser
        {
            public function parse(array $payload): array
            {
                throw new \RuntimeException('boom');
            }
        });

        $this->assertSame(WslaEventKind::Unknown, $registry->parse(['x' => 1])[0]->kind);
    }

    public function test_a_registered_parser_sends_what_it_understands_to_the_queue_and_still_scrubs_the_sample(): void
    {
        Queue::fake();
        app(WslaParserRegistry::class)->register(new FakeWslaParser);

        $this->postJson("/api/v1/integrations/wsla/webhook/{$this->integration->uuid}/".str_repeat('A', 44), ['t_kind' => 'in', 't_id' => 'wamid.X1', 't_phone' => '966551234567', 't_body' => 'سري جدا'])->assertOk();

        Queue::assertPushed(ProcessWslaEvent::class, 1);

        $stored = json_encode($this->asTenant($this->a['tenant'], fn () => WhatsappEvent::query()->where('event_type', WhatsappEvent::TYPE_WSLA_CAPTURE)->firstOrFail()->payload), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('966551234567', $stored);
        $this->assertStringNotContainsString('سري جدا', $stored);
    }

    // ------------------------------------------------ a customer reply

    public function test_a_customer_message_becomes_one_reply_with_one_alert_to_the_owner(): void
    {
        Event::fake([LeadReplied::class]);
        $lead = $this->lead();
        $this->outbound($lead, 'wamid.OUT1');

        $this->assertSame('processed', $this->feed($this->in('wamid.IN1', 'أبغى تفاصيل')));

        $this->assertSame(1, $this->inboundCount($lead));
        Event::assertDispatchedTimes(LeadReplied::class, 1);

        $message = $this->asTenant($this->a['tenant'], fn () => LeadMessage::query()->where('provider_message_id', 'wamid.IN1')->firstOrFail());
        $this->assertSame('wsla', $message->provider);
        $this->assertSame(MessageStatus::Received, $message->status);
        $this->assertNull($message->provider_payload, 'the raw delivery is never kept on the message');

        $fresh = $this->asTenant($this->a['tenant'], fn () => $lead->fresh());
        $this->assertNotNull($fresh->first_response_at);
        $this->assertNotNull($fresh->whatsapp_opt_in_at);

        // The staff notification, through the existing customer_reply category, to the lead's owner and no one else.
        $mine = $this->actingAs($this->rep)->getJson('/api/v1/notifications?category=customer_reply')->assertOk()->json('data');
        $this->assertCount(1, $mine['notifications']);
        $this->assertSame("/leads/{$lead->uuid}?view=whatsapp", $mine['notifications'][0]['data']['link']);

        // It is in the ledger, as a real (not test) message, and in the lead's conversation (the timeline).
        $ledger = WhatsappInboundMessage::withoutGlobalScopes()->where('provider', 'wsla')->firstOrFail();
        $this->assertSame($lead->id, $ledger->lead_id);
        $this->assertFalse((bool) $ledger->is_test);
        $this->assertSame($this->integration->id, $ledger->integration_id);

        $timeline = $this->actingAs($this->manager)->getJson("/api/v1/leads/{$lead->uuid}/timeline?kind=whatsapp")->assertOk()->json('data');
        $this->assertSame(['outbound', 'inbound'], collect($timeline['items'])->pluck('message.direction')->reverse()->values()->all());
        $this->assertSame(2, $timeline['counts']['whatsapp'], 'the chip counts what the list holds');
    }

    public function test_a_repeated_delivery_changes_nothing_not_the_message_not_the_event_not_the_alert(): void
    {
        Event::fake([LeadReplied::class]);
        $lead = $this->lead();
        $this->outbound($lead, 'wamid.OUT1');

        $this->assertSame('processed', $this->feed($this->in('wamid.IN1')));
        $this->assertSame('duplicate', $this->feed($this->in('wamid.IN1')));
        $this->assertSame('duplicate', $this->feed($this->in('wamid.IN1', 'نفس الرسالة بنص مختلف')));

        $this->assertSame(1, $this->inboundCount($lead));
        $this->assertCount(1, $this->rows());
        Event::assertDispatchedTimes(LeadReplied::class, 1);
        $this->assertSame(1, WhatsappInboundMessage::withoutGlobalScopes()->where('provider', 'wsla')->count());
    }

    public function test_a_second_message_in_a_row_is_not_a_second_reply(): void
    {
        Event::fake([LeadReplied::class]);
        $lead = $this->lead();
        $this->outbound($lead, 'wamid.OUT1');

        $this->feed($this->in('wamid.IN1', 'أول رسالة'));
        $this->feed($this->in('wamid.IN2', 'ورسالة ثانية'));

        $this->assertSame(2, $this->inboundCount($lead));
        Event::assertDispatchedTimes(LeadReplied::class, 1);
    }

    public function test_the_same_provider_id_on_another_workspace_is_another_event(): void
    {
        Event::fake([LeadReplied::class]);
        $integrationB = $this->connect($this->b['tenant'], 'B');
        $leadA = $this->lead();
        $leadB = $this->lead($this->b['tenant'], self::PHONE, ['assigned_to' => null]);

        $this->assertSame('processed', $this->feed($this->in('wamid.SAME'), $this->integration));
        $this->assertSame('processed', $this->feed($this->in('wamid.SAME'), $integrationB));

        $this->assertSame(1, $this->inboundCount($leadA));
        $this->assertSame(1, $this->asTenant($this->b['tenant'], fn () => LeadMessage::query()->where('lead_id', $leadB->id)->count()));
    }

    public function test_tenant_isolation_an_event_on_workspace_a_never_creates_or_attaches_to_workspace_b(): void
    {
        Event::fake([LeadReplied::class]);
        // The number exists ONLY in workspace B.
        $this->connect($this->b['tenant'], 'B');
        $leadB = $this->lead($this->b['tenant'], '+966599999999', ['assigned_to' => null]);

        $result = $this->feed($this->in('wamid.CROSS', 'مرحبا', ['phone' => '966599999999']), $this->integration);

        $this->assertSame('unmatched', $result);
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => LeadMessage::query()->where('lead_id', $leadB->id)->count()));
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => WslaEvent::query()->count()));
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => Lead::query()->where('phone_normalized', '+966599999999')->count()), 'a stranger never becomes a lead');
        $this->assertSame(0, WhatsappInboundMessage::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
        Event::assertNotDispatched(LeadReplied::class);

        // The row is A's, with A's reason.
        $row = $this->rows()->first();
        $this->assertSame('unmatched', $row->outcome);
        $this->assertSame('no_matching_lead', $row->reason);
        $this->assertSame($this->a['tenant']->id, $row->tenant_id);
    }

    // ------------------------------------------------ what is never a reply

    public function test_statuses_echoes_and_test_messages_are_never_customer_replies(): void
    {
        Event::fake([LeadReplied::class]);
        $lead = $this->lead();
        $this->outbound($lead, 'wamid.OUT1');

        $this->assertSame('status_applied', $this->feed($this->receipt('wamid.OUT1', 'delivered')));
        $this->assertSame('echo', $this->feed(new NormalizedWslaEvent(WslaEventKind::OutgoingEcho, 'wamid.ECHO1', '966551234567', 'رد من الموظف')));
        $this->assertSame('test', $this->feed($this->in('wamid.TEST1', 'تجربة', ['test' => true])));

        $this->assertSame(0, $this->inboundCount($lead));
        Event::assertNotDispatched(LeadReplied::class);
        $this->assertSame([], $this->actingAs($this->rep)->getJson('/api/v1/notifications?category=customer_reply')->json('data.notifications'));

        // Only the test message reaches the ledger, and it is labelled; the real-message counts do not move.
        $ledger = WhatsappInboundMessage::withoutGlobalScopes()->get();
        $this->assertCount(1, $ledger);
        $this->assertTrue((bool) $ledger->first()->is_test);
        $this->assertNull($ledger->first()->lead_id);
        $this->assertNull($this->asTenant($this->a['tenant'], fn () => $lead->fresh()->first_response_at));
    }

    public function test_an_event_missing_its_id_or_its_number_is_quarantined_not_repaired(): void
    {
        $this->assertSame('quarantined', $this->feed(new NormalizedWslaEvent(WslaEventKind::IncomingMessage, null, '966551234567', 'x')));
        $this->assertSame('quarantined', $this->feed(new NormalizedWslaEvent(WslaEventKind::IncomingMessage, 'wamid.1', null, 'x')));
        $this->assertSame('quarantined', $this->feed(new NormalizedWslaEvent(WslaEventKind::StatusEvent, 'wamid.1', null, null, 'text', 'weird')));
        $this->assertCount(0, $this->rows());
    }

    // ------------------------------------------------ statuses out of order

    public function test_statuses_arriving_out_of_order_never_walk_a_message_backwards(): void
    {
        $lead = $this->lead();
        $message = $this->outbound($lead, 'wamid.OUT1', 'sent');
        $t = now()->timestamp;

        $this->feed($this->receipt('wamid.OUT1', 'read', $t + 30));
        $this->feed($this->receipt('wamid.OUT1', 'delivered', $t + 10));
        $this->feed($this->receipt('wamid.OUT1', 'sent', $t));

        $m = $this->asTenant($this->a['tenant'], fn () => $message->fresh());
        $this->assertSame(MessageStatus::Read, $m->status);
        $this->assertNotNull($m->read_at);
        $this->assertNotNull($m->delivered_at, 'the late "delivered" is still recorded as a time');

        // And a repeat of the same status is a no-op.
        $this->assertSame('duplicate', $this->feed($this->receipt('wamid.OUT1', 'read', $t + 30)));
    }

    public function test_a_failed_status_keeps_its_reason_and_a_status_for_a_stranger_is_unmatched(): void
    {
        $lead = $this->lead();
        $message = $this->outbound($lead, 'wamid.OUT1', 'sent');

        $this->feed($this->receipt('wamid.OUT1', 'failed', null, ['code' => '131026', 'reason' => 'Message undeliverable']));
        $this->assertSame('unmatched', $this->feed($this->receipt('wamid.NOPE', 'delivered')));

        $m = $this->asTenant($this->a['tenant'], fn () => $message->fresh());
        $this->assertSame(MessageStatus::Failed, $m->status);
        $this->assertSame('131026', $m->failure_code);
    }

    public function test_a_status_can_never_land_on_a_message_the_customer_sent(): void
    {
        Event::fake([LeadReplied::class]);
        $lead = $this->lead();
        $this->feed($this->in('wamid.IN1', 'رسالة العميل'));

        $this->assertSame('unmatched', $this->feed($this->receipt('wamid.IN1', 'failed', null, ['reason' => 'نص مهاجم'])));

        $m = $this->asTenant($this->a['tenant'], fn () => LeadMessage::query()->where('provider_message_id', 'wamid.IN1')->firstOrFail());
        $this->assertSame(MessageStatus::Received, $m->status);
        $this->assertNull($m->failure_reason);
    }

    // ------------------------------------------------ the right person and the right opportunity

    public function test_a_person_with_one_opportunity_per_project_and_no_evidence_goes_to_needs_assignment_never_the_first(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $p2 = $this->project('مشروع الياسمين');
        $first = $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $second = $this->lead(null, self::PHONE, ['project_id' => $p2->id]);

        $this->assertSame('needs_assignment', $this->feed($this->in('wamid.AMB1', 'أبغى أعرف السعر')));

        $this->assertSame(0, $this->inboundCount($first));
        $this->assertSame(0, $this->inboundCount($second));
        Event::assertNotDispatched(LeadReplied::class);

        $row = $this->rows('needs_assignment')->first();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $row->candidate_lead_ids);
        $this->assertNull($row->lead_id);

        // Counted as a message that really arrived, tied to nobody.
        $ledger = WhatsappInboundMessage::withoutGlobalScopes()->where('provider', 'wsla')->firstOrFail();
        $this->assertNull($ledger->lead_id);

        // The managers hear once, in the existing customer_reply category; the rep does not.
        $managers = $this->actingAs($this->manager)->getJson('/api/v1/notifications?category=customer_reply')->json('data.notifications');
        $this->assertCount(1, $managers);
        $this->assertSame('customer_reply_unassigned', $managers[0]['data']['kind']);
        $this->assertSame([], $this->actingAs($this->rep)->getJson('/api/v1/notifications?category=customer_reply')->json('data.notifications'));
    }

    public function test_the_waiting_list_lets_a_manager_place_the_message_once(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $p2 = $this->project('مشروع الياسمين');
        $first = $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $second = $this->lead(null, self::PHONE, ['project_id' => $p2->id]);
        $this->feed($this->in('wamid.AMB1', 'أبغى أعرف السعر'));
        $id = $this->rows('needs_assignment')->first()->uuid;

        $list = $this->actingAs($this->manager)->getJson('/api/v1/inbox/needs-assignment')->assertOk()->json('data');
        $this->assertSame(1, $list['count']);
        $this->assertSame('أبغى أعرف السعر', $list['items'][0]['text']);
        $this->assertCount(2, $list['items'][0]['opportunities']);

        // A rep cannot place it.
        $this->actingAs($this->rep)->getJson('/api/v1/inbox/needs-assignment')->assertForbidden();
        $this->actingAs($this->rep)->postJson("/api/v1/inbox/needs-assignment/{$id}/assign", ['lead_id' => $second->uuid])->assertForbidden();

        $this->actingAs($this->manager)->postJson("/api/v1/inbox/needs-assignment/{$id}/assign", ['lead_id' => $second->uuid])->assertOk();

        $this->assertSame(0, $this->inboundCount($first));
        $this->assertSame(1, $this->inboundCount($second));
        Event::assertDispatchedTimes(LeadReplied::class, 1);
        $this->assertSame($second->id, WhatsappInboundMessage::withoutGlobalScopes()->where('provider', 'wsla')->value('lead_id'));

        $row = $this->rows('resolved')->first();
        $this->assertNull($row->getRawOriginal('body'), 'the waiting text is dropped once it is placed');
        $this->assertSame($this->manager->id, $row->resolved_by);

        // Placing it twice, or on the other opportunity afterwards, is refused and changes nothing.
        $this->actingAs($this->manager)->postJson("/api/v1/inbox/needs-assignment/{$id}/assign", ['lead_id' => $first->uuid])->assertNotFound();
        $this->assertSame(1, $this->inboundCount($second));
        $this->assertSame(0, $this->inboundCount($first));
        $this->assertSame(0, $this->actingAs($this->manager)->getJson('/api/v1/inbox/needs-assignment')->json('data.count'));
    }

    public function test_a_message_can_only_be_placed_on_one_of_its_own_candidates(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $p2 = $this->project('مشروع الياسمين');
        $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $this->lead(null, self::PHONE, ['project_id' => $p2->id]);
        $stranger = $this->lead(null, '+966500000001');
        $this->feed($this->in('wamid.AMB1'));
        $id = $this->rows('needs_assignment')->first()->uuid;

        $this->actingAs($this->manager)->postJson("/api/v1/inbox/needs-assignment/{$id}/assign", ['lead_id' => $stranger->uuid])->assertStatus(422);
        $this->assertSame(0, $this->inboundCount($stranger));
        $this->assertCount(1, $this->rows('needs_assignment'));
    }

    public function test_tenant_isolation_another_workspace_cannot_see_or_place_a_waiting_message(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $p2 = $this->project('مشروع الياسمين');
        $one = $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $this->lead(null, self::PHONE, ['project_id' => $p2->id]);
        $this->feed($this->in('wamid.AMB1'));
        $id = $this->rows('needs_assignment')->first()->uuid;

        $this->assertSame(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/inbox/needs-assignment')->assertOk()->json('data.count'));
        $this->actingAs($this->b['admin'])->postJson("/api/v1/inbox/needs-assignment/{$id}/assign", ['lead_id' => $one->uuid])->assertNotFound();
        $this->assertSame(0, $this->inboundCount($one));
    }

    public function test_evidence_in_the_message_chooses_between_projects_the_provider_says_which_message_it_answers(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $p2 = $this->project('مشروع الياسمين');
        $first = $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $second = $this->lead(null, self::PHONE, ['project_id' => $p2->id]);
        $this->outbound($second, 'wamid.OUT2');

        $this->assertSame('processed', $this->feed($this->in('wamid.IN1', 'نعم', ['reply_to' => 'wamid.OUT2'])));

        $this->assertSame(1, $this->inboundCount($second));
        $this->assertSame(0, $this->inboundCount($first));
        $this->assertCount(0, $this->rows('needs_assignment'));
    }

    public function test_a_campaign_reference_in_the_text_chooses_the_project_it_belongs_to(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $p2 = $this->project('مشروع الياسمين');
        $first = $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $second = $this->lead(null, self::PHONE, ['project_id' => $p2->id]);

        $link = $this->actingAs($this->manager)->postJson('/api/v1/tracking/links', [
            'name' => 'واتساب الياسمين', 'channel' => 'snapchat', 'project_id' => $p2->uuid,
            'destination_type' => 'whatsapp', 'whatsapp_number' => '0512345678', 'whatsapp_text' => 'مرحبا',
        ])->assertCreated()->json('data.link');
        $ref = $this->asTenant($this->a['tenant'], fn () => TrackingLink::query()->where('token', $link['token'])->value('wa_ref'));
        $this->assertNotEmpty($ref);

        $this->assertSame('processed', $this->feed($this->in('wamid.IN1', "أبغى تفاصيل\nRef: {$ref}")));

        $this->assertSame(1, $this->inboundCount($second));
        $this->assertSame(0, $this->inboundCount($first));
        $this->assertSame('verified', WhatsappInboundMessage::withoutGlobalScopes()->where('provider', 'wsla')->value('attribution_status'));
    }

    public function test_an_unplaced_duplicate_never_outranks_the_opportunity_in_a_project(): void
    {
        Event::fake([LeadReplied::class]);
        $p1 = $this->project('مشروع النرجس');
        $placed = $this->lead(null, self::PHONE, ['project_id' => $p1->id]);
        $unplaced = $this->lead(null, self::PHONE);

        $this->assertSame('processed', $this->feed($this->in('wamid.IN1')));

        $this->assertSame(1, $this->inboundCount($placed));
        $this->assertSame(0, $this->inboundCount($unplaced));
    }

    public function test_a_number_nobody_has_is_recorded_as_sent_but_never_becomes_a_lead(): void
    {
        Event::fake([LeadReplied::class]);

        $this->assertSame('unmatched', $this->feed($this->in('wamid.IN1', 'من أنتم؟', ['phone' => '966566666666'])));

        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => Lead::query()->count()));
        $this->assertSame(1, WhatsappInboundMessage::withoutGlobalScopes()->where('provider', 'wsla')->count());
        Event::assertNotDispatched(LeadReplied::class);
    }

    // ------------------------------------------------ the follow-up sequence

    private function sequenceRunning(Lead $lead): ContactSequenceRun
    {
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            ContactSequence::create(['name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [180, 1440], 'max_attempts' => 3, 'working_hours_only' => false, 'missed_grace_minutes' => 60, 'max_missed' => 2]);
            app(ContactSequenceEngine::class)->start($lead);
        });

        return $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->where('lead_id', $lead->id)->firstOrFail());
    }

    /**
     * Hands every lead event the pipeline raised to the product's real follow-up engine, the way its queued listener does. (The queue
     * listener itself cannot be unserialised on PHP 8.3, which the local box runs; CI runs 8.4. The engine is the same.)
     */
    private function deliverEventsToSequence(): void
    {
        foreach ([LeadReplied::class, LeadSignal::class] as $class) {
            foreach (Event::dispatched($class) as [$event]) {
                $this->asTenant($this->a['tenant'], fn () => app(ContactSequenceEngine::class)->onEvent($event));
            }
        }
    }

    public function test_the_first_real_inbound_marks_the_channel_receive_tested_and_a_test_message_does_not(): void
    {
        $this->lead();
        Event::fake([LeadReplied::class, LeadSignal::class]);

        $this->feed($this->in('wamid.T1', 'تجربة', ['test' => true]));
        $this->assertNull($this->integration->fresh()->config['receive_tested_at'] ?? null);

        $this->feed($this->in('wamid.R1', 'مرحبا'));
        $first = $this->integration->fresh()->config['receive_tested_at'] ?? null;
        $this->assertNotNull($first);

        $this->feed($this->in('wamid.R2', 'مرة ثانية'));
        $this->assertSame($first, $this->integration->fresh()->config['receive_tested_at']);
    }

    public function test_a_reply_stops_the_follow_up_sequence(): void
    {
        $lead = $this->lead();
        $this->outbound($lead, 'wamid.OUT1');
        $run = $this->sequenceRunning($lead);
        $this->assertSame('active', $run->status);
        Event::fake([LeadReplied::class, LeadSignal::class]);

        $this->feed($this->in('wamid.IN1', 'نعم مهتم'));
        Event::assertDispatchedTimes(LeadReplied::class, 1);
        $this->deliverEventsToSequence();

        $run = $this->asTenant($this->a['tenant'], fn () => $run->fresh());
        $this->assertSame('stopped', $run->status);
        $this->assertSame('replied', $run->stop_reason);
    }

    public function test_an_opt_out_message_stops_the_sequence_and_records_the_refusal(): void
    {
        $lead = $this->lead();
        $run = $this->sequenceRunning($lead);
        Event::fake([LeadReplied::class, LeadSignal::class]);

        $this->feed($this->in('wamid.STOP1', 'إيقاف'));
        $this->deliverEventsToSequence();

        $fresh = $this->asTenant($this->a['tenant'], fn () => $lead->fresh());
        $this->assertNotNull($fresh->whatsapp_opt_out_at);
        $this->assertSame('stopped', $this->asTenant($this->a['tenant'], fn () => $run->fresh()->status));
    }

    // ------------------------------------------------ the queue entry

    public function test_the_job_runs_the_pipeline_for_its_integration_and_is_safe_to_run_twice(): void
    {
        Event::fake([LeadReplied::class]);
        $lead = $this->lead();
        $event = $this->in('wamid.IN9')->toArray();

        (new ProcessWslaEvent($this->integration->id, $event))->handle(app(WslaPipeline::class));
        (new ProcessWslaEvent($this->integration->id, $event))->handle(app(WslaPipeline::class));

        $this->assertSame(1, $this->inboundCount($lead));
        Event::assertDispatchedTimes(LeadReplied::class, 1);
    }

    public function test_the_event_travels_the_queue_as_plain_scalars_only(): void
    {
        $array = $this->in('wamid.IN9', 'نص', ['referral' => ['source_type' => 'ad']])->toArray();

        $this->assertSame(json_decode(json_encode($array), true), $array);
        $this->assertEquals($this->in('wamid.IN9', 'نص', ['referral' => ['source_type' => 'ad'], 'at' => $array['occurred_at']]), NormalizedWslaEvent::fromArray($array));
    }
}
