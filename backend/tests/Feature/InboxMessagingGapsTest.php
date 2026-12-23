<?php

namespace Tests\Feature;

use App\Domain\Inbox\AutoReplies;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Jobs\RunInboxAutoReply;
use App\Jobs\SendScheduledWhatsappMessage;
use App\Models\InboxAutoReply;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Models\TenantSetting;
use App\Services\Whatsapp\WhatsappSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The messaging gaps of the inbox: first-reply and out-of-hours auto-replies, a WhatsApp message written for later
 * and taken back, and bulk actions over many conversations. Fake providers only: Meta is a faked HTTP client.
 */
class InboxMessagingGapsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);

        $this->t = $this->provisionTenant('Auto Reply Co');
        $this->connect($this->t['tenant']);
        $this->lead = $this->lead($this->t['tenant'], 'سلمان', '0551234567');
    }

    private function connect($tenant): void
    {
        $this->asTenant($tenant, fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.random_int(1000, 9999)],
            'credentials' => ['access_token' => 'fake', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
    }

    private function lead($tenant, string $name, string $phone): Lead
    {
        return $this->asTenant($tenant, fn () => Lead::create([
            'full_name' => $name, 'first_name' => $name, 'phone' => $phone,
            'phone_normalized' => '+966'.substr($phone, 1),
        ]));
    }

    private function template($tenant, string $body, array $extra = [], string $channel = 'whatsapp'): MessageTemplate
    {
        return $this->asTenant($tenant, fn () => MessageTemplate::create([
            'name' => 'قالب '.substr(md5($body), 0, 6), 'body' => $body, 'channel' => $channel, 'is_active' => true,
        ] + $extra));
    }

    private function inbound(Lead $lead, $tenant = null, string $body = 'السلام عليكم'): LeadMessage
    {
        return $this->asTenant($tenant ?? $this->t['tenant'], function () use ($lead, $body) {
            $message = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'body' => $body, 'status' => 'received',
            ]);
            app(AutoReplies::class)->onInbound($message);

            return $message;
        });
    }

    private function configure(array $rules, array $extra = [])
    {
        return $this->actingAs($this->t['admin'])->patchJson('/api/v1/settings/inbox-auto-replies', ['rules' => $rules] + $extra);
    }

    /** @return Collection<int,LeadMessage> */
    private function ours(Lead $lead)
    {
        return LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->where('direction', 'outbound')->get();
    }

    private function quietNow(): void
    {
        $tz = 'Asia/Riyadh';
        $this->asTenant($this->t['tenant'], fn () => TenantSetting::query()->first()->forceFill([
            'timezone' => $tz, 'quiet_hours_enabled' => true,
            'quiet_hours_start' => now($tz)->subHour()->format('H:i'), 'quiet_hours_end' => now($tz)->addHours(2)->format('H:i'),
        ])->save());
    }

    // ------------------------------------------------------------ first reply

    public function test_a_message_the_system_wrote_says_so_in_the_thread_and_the_inbox(): void
    {
        $template = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();
        $this->inbound($this->lead);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages", ['body' => 'معك محمد'])->assertCreated()->assertJsonPath('data.message.automated', false);

        $thread = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads/{$this->lead->uuid}/messages")->assertOk()->json('data');
        $byBody = collect($thread)->keyBy('body');
        $this->assertTrue($byBody['أهلًا']['automated']);
        $this->assertFalse($byBody['معك محمد']['automated']);
        $this->assertFalse($byBody['السلام عليكم']['automated'], 'what the customer wrote is nobody\'s automation');

        $this->actingAs($this->t['admin'])->getJson('/api/v1/inbox?state=all')->assertJsonPath('data.0.automated', false);
    }

    public function test_the_first_reply_goes_once_through_the_sender_and_is_not_repeated(): void
    {
        $template = $this->template($this->t['tenant'], 'أهلًا {{name}}، وصلتنا رسالتك.');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();

        $this->inbound($this->lead);

        $sent = $this->ours($this->lead);
        $this->assertCount(1, $sent);
        $this->assertSame('أهلًا سلمان، وصلتنا رسالتك.', $sent[0]->body);
        $this->assertNull($sent[0]->user_id, 'an automatic reply has no author');
        $this->assertSame('sent', $sent[0]->status->value);
        $this->assertDatabaseHas('inbox_auto_replies', ['lead_id' => $this->lead->id, 'kind' => 'first_reply', 'status' => 'sent', 'lead_message_id' => $sent[0]->id]);

        // The customer writes again: the conversation has been answered once, and that is enough.
        $this->inbound($this->lead, body: 'هل أحد موجود؟');
        $this->assertCount(1, $this->ours($this->lead));
    }

    public function test_a_customer_we_already_wrote_to_by_hand_gets_no_first_reply(): void
    {
        $template = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();

        $this->asTenant($this->t['tenant'], fn () => LeadMessage::create([
            'lead_id' => $this->lead->id, 'user_id' => $this->t['admin']->id, 'direction' => 'outbound', 'channel' => 'whatsapp', 'body' => 'مرحبا', 'status' => 'sent',
        ]));

        $this->inbound($this->lead);

        $this->assertCount(1, $this->ours($this->lead), 'only the rep\'s own message');
        $this->assertDatabaseCount('inbox_auto_replies', 0);
    }

    public function test_an_opted_out_customer_is_never_answered_and_the_reason_is_kept(): void
    {
        $template = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();
        $this->lead->forceFill(['whatsapp_opt_out_at' => now()])->saveQuietly();

        $this->inbound($this->lead);

        $this->assertCount(0, $this->ours($this->lead));
        $this->assertDatabaseHas('inbox_auto_replies', ['lead_id' => $this->lead->id, 'status' => 'skipped']);
    }

    // ---------------------------------------------------------- out of hours

    public function test_the_out_of_hours_reply_goes_only_when_the_workspace_is_closed(): void
    {
        $closed = $this->template($this->t['tenant'], 'نحن خارج الدوام، نرد عليك أول الصباح.');
        $hello = $this->template($this->t['tenant'], 'أهلًا بك');
        $this->configure([
            'out_of_hours' => ['whatsapp' => ['enabled' => true, 'template_id' => $closed->uuid]],
            'first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $hello->uuid]],
        ])->assertOk();

        // A workspace that never said when it works is always open: no "we are closed" is ever sent.
        $this->inbound($this->lead);
        $this->assertSame(['أهلًا بك'], $this->ours($this->lead)->pluck('body')->all());

        // Open on no day at all: closed every hour of the week.
        $other = $this->lead($this->t['tenant'], 'ماجد', '0552223333');
        $this->asTenant($this->t['tenant'], fn () => TenantSetting::query()->first()->forceFill(['work_days' => [1, 2, 3, 4, 5, 6, 7], 'work_starts_at' => '00:00', 'work_ends_at' => '00:01'])->save());
        $this->travelTo(now()->setTimezone('Asia/Riyadh')->setTime(14, 0));
        $this->inbound($other);

        $this->assertSame(['نحن خارج الدوام، نرد عليك أول الصباح.'], $this->ours($other)->pluck('body')->all(), 'the closed message wins over the generic hello');
        $this->assertDatabaseHas('inbox_auto_replies', ['lead_id' => $other->id, 'kind' => 'out_of_hours', 'status' => 'sent']);
    }

    // --------------------------------------------------- quiet hours and a person

    public function test_quiet_hours_defer_the_reply_and_it_goes_when_they_end(): void
    {
        Queue::fake([RunInboxAutoReply::class]);
        $template = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();
        $this->quietNow();

        $this->inbound($this->lead);

        Queue::assertPushed(RunInboxAutoReply::class, fn ($job) => $job->delay !== null);
        $this->assertCount(0, $this->ours($this->lead), 'nothing leaves during quiet hours');
        $row = InboxAutoReply::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertTrue($row->run_at->isFuture());

        $this->travelTo($row->run_at->copy()->addMinute());
        (new RunInboxAutoReply($row->id))->handle(app(AutoReplies::class), app(TenantContext::class));

        $this->assertCount(1, $this->ours($this->lead));
        $this->assertSame('sent', $row->fresh()->status);
    }

    public function test_a_person_replying_stops_the_waiting_auto_reply(): void
    {
        Queue::fake([RunInboxAutoReply::class]);
        $template = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();
        $this->quietNow();
        $this->inbound($this->lead);
        $row = InboxAutoReply::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages", ['body' => 'معك محمد'])->assertCreated();

        $this->travelTo($row->run_at->copy()->addMinute());
        (new RunInboxAutoReply($row->id))->handle(app(AutoReplies::class), app(TenantContext::class));

        $this->assertSame('stopped', $row->fresh()->status);
        $this->assertSame(['معك محمد'], $this->ours($this->lead)->pluck('body')->all());
    }

    // ---------------------------------------------------- the 24 hour window

    public function test_after_the_window_closed_only_an_approved_template_may_carry_the_reply(): void
    {
        Queue::fake([RunInboxAutoReply::class]);
        $plain = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $plain->uuid]]])->assertOk();
        $this->quietNow();
        $this->inbound($this->lead);
        $row = InboxAutoReply::withoutGlobalScopes()->firstOrFail();

        // The reply waits past the customer's 24 hours: free text is refused, and nothing is sent to Meta.
        $this->travelTo(now()->addHours(30));
        $row->forceFill(['run_at' => now()->subMinute()])->save();
        (new RunInboxAutoReply($row->id))->handle(app(AutoReplies::class), app(TenantContext::class));

        $this->assertSame('skipped', $row->fresh()->status);
        $this->assertStringContainsString('24-hour', (string) $row->fresh()->reason);
        Http::assertNothingSent();

        // The same moment with an approved template: it goes as the template, not as text.
        $lead = $this->lead($this->t['tenant'], 'عبدالله', '0557778888');
        $this->travelBack();
        $approved = $this->template($this->t['tenant'], 'أهلًا {{name}}', ['meta_template_name' => 'welcome_v1', 'meta_language' => 'ar', 'meta_parameters' => [], 'approval_status' => 'approved']);
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $approved->uuid]]])->assertOk();
        $this->inbound($lead);
        $second = InboxAutoReply::withoutGlobalScopes()->where('lead_id', $lead->id)->firstOrFail();
        $this->travelTo(now()->addHours(30));
        $second->forceFill(['run_at' => now()->subMinute()])->save();
        (new RunInboxAutoReply($second->id))->handle(app(AutoReplies::class), app(TenantContext::class));

        $this->assertSame('sent', $second->fresh()->status);
        Http::assertSent(fn ($request) => ($request->data()['type'] ?? null) === 'template' && ($request->data()['template']['name'] ?? null) === 'welcome_v1');
    }

    // --------------------------------------------------------------- the settings

    public function test_only_an_admin_sets_the_auto_replies_and_a_message_of_another_workspace_is_refused(): void
    {
        $mine = $this->template($this->t['tenant'], 'أهلًا');
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);

        $this->actingAs($rep)->patchJson('/api/v1/settings/inbox-auto-replies', ['rules' => ['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $mine->uuid]]]])->assertForbidden();

        $other = $this->provisionTenant('Other Co');
        $theirs = $this->template($other['tenant'], 'رسالة غيرنا');

        // By its uuid, from another workspace: not found, never attached.
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $theirs->uuid]]])->assertStatus(422);
        // On: needs a message.
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true]]])->assertStatus(422);
        // A WhatsApp message cannot answer by email.
        $this->configure(['first_reply' => ['email' => ['enabled' => true, 'template_id' => $mine->uuid]]])->assertStatus(422);

        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $mine->uuid]]])
            ->assertOk()
            ->assertJsonPath('data.rules.first_reply.whatsapp.template_name', $mine->name)
            ->assertJsonPath('data.working_hours.configured', false);
    }

    public function test_one_workspace_settings_and_replies_never_reach_another(): void
    {
        $template = $this->template($this->t['tenant'], 'أهلًا');
        $this->configure(['first_reply' => ['whatsapp' => ['enabled' => true, 'template_id' => $template->uuid]]])->assertOk();

        $b = $this->provisionTenant('Beta Co');
        $this->connect($b['tenant']);
        $leadB = $this->lead($b['tenant'], 'عميل بيتا', '0559990000');

        // B has not turned anything on: A's setting does not answer B's customer, and B reads nothing of A's.
        $this->inbound($leadB, $b['tenant']);
        $this->assertCount(0, $this->ours($leadB));
        $this->actingAs($b['admin'])->getJson('/api/v1/settings/inbox-auto-replies')
            ->assertOk()
            ->assertJsonPath('data.rules.first_reply.whatsapp.enabled', false)
            ->assertJsonPath('data.rules.first_reply.whatsapp.template_id', null);

        // And the log is the workspace's own.
        $this->inbound($this->lead);
        $this->assertSame(0, $this->asTenant($b['tenant'], fn () => InboxAutoReply::query()->count()));
        $this->assertSame(1, $this->asTenant($this->t['tenant'], fn () => InboxAutoReply::query()->count()));
    }

    // ---------------------------------------------------- scheduled WhatsApp

    private function schedule(Lead $lead, array $body, $as = null)
    {
        return $this->actingAs($as ?? $this->t['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", $body);
    }

    public function test_a_whatsapp_message_waits_for_its_time_and_can_be_taken_back(): void
    {
        Queue::fake([SendScheduledWhatsappMessage::class]);
        $this->inbound($this->lead); // the window is open
        $at = now()->addHours(3);

        $response = $this->schedule($this->lead, ['body' => 'نتواصل معك لاحقًا', 'scheduled_for' => $at->toIso8601String()])->assertCreated();
        $id = $response->json('data.message.id');
        $response->assertJsonPath('data.message.status', 'pending');
        Queue::assertPushed(SendScheduledWhatsappMessage::class);
        Http::assertNothingSent();

        // A worker that picks it up early leaves it waiting.
        $message = LeadMessage::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();
        (new SendScheduledWhatsappMessage($message->id))->handle(app(WhatsappSender::class), app(TenantContext::class));
        Http::assertNothingSent();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$id}/cancel")->assertOk();
        $this->assertSame('cancelled', $message->fresh()->failure_code);

        $this->travelTo($at->copy()->addMinute());
        (new SendScheduledWhatsappMessage($message->id))->handle(app(WhatsappSender::class), app(TenantContext::class));
        Http::assertNothingSent();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$id}/cancel")->assertStatus(422);
    }

    public function test_a_scheduled_whatsapp_message_goes_out_at_its_time(): void
    {
        Queue::fake([SendScheduledWhatsappMessage::class]);
        $this->inbound($this->lead);
        $at = now()->addHours(2);

        $id = $this->schedule($this->lead, ['body' => 'تذكير بموعدنا', 'scheduled_for' => $at->toIso8601String()])->assertCreated()->json('data.message.id');
        $message = LeadMessage::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();

        $this->travelTo($at->copy()->addMinute());
        (new SendScheduledWhatsappMessage($message->id))->handle(app(WhatsappSender::class), app(TenantContext::class));
        // Delivered twice by the queue: one send.
        (new SendScheduledWhatsappMessage($message->id))->handle(app(WhatsappSender::class), app(TenantContext::class));

        $this->assertSame('sent', $message->fresh()->status->value);
        Http::assertSentCount(1);
    }

    public function test_scheduling_is_refused_now_when_it_could_never_be_delivered(): void
    {
        Queue::fake([SendScheduledWhatsappMessage::class]);

        // No message from the customer: free text for tomorrow has no window to travel in.
        $this->schedule($this->lead, ['body' => 'غدًا', 'scheduled_for' => now()->addDay()->toIso8601String()])->assertStatus(422);

        // Their message is a day old by then, but an approved template can start the conversation.
        $this->inbound($this->lead);
        $this->schedule($this->lead, ['body' => 'بعد يومين', 'scheduled_for' => now()->addDays(2)->toIso8601String()])->assertStatus(422);
        $approved = $this->template($this->t['tenant'], 'أهلًا {{name}}', ['meta_template_name' => 'follow_v1', 'meta_language' => 'ar', 'meta_parameters' => [], 'approval_status' => 'approved']);
        $this->schedule($this->lead, ['template_uuid' => $approved->uuid, 'scheduled_for' => now()->addDays(2)->toIso8601String()])->assertCreated();

        // Someone who asked to stop is not scheduled either, and a past time is not a schedule.
        $this->lead->forceFill(['whatsapp_opt_out_at' => now()])->saveQuietly();
        $this->schedule($this->lead, ['body' => 'x', 'scheduled_for' => now()->addHour()->toIso8601String()])->assertStatus(422);
        $this->schedule($this->lead, ['body' => 'x', 'scheduled_for' => now()->subHour()->toIso8601String()])->assertStatus(422);
    }

    public function test_the_opt_out_between_scheduling_and_sending_wins(): void
    {
        Queue::fake([SendScheduledWhatsappMessage::class]);
        $this->inbound($this->lead);
        $at = now()->addHours(2);
        $id = $this->schedule($this->lead, ['body' => 'لاحقًا', 'scheduled_for' => $at->toIso8601String()])->assertCreated()->json('data.message.id');
        $message = LeadMessage::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();

        $this->lead->forceFill(['whatsapp_opt_out_at' => now()])->saveQuietly();
        $this->travelTo($at->copy()->addMinute());
        (new SendScheduledWhatsappMessage($message->id))->handle(app(WhatsappSender::class), app(TenantContext::class));

        $this->assertSame('opted_out', $message->fresh()->failure_code);
        Http::assertNothingSent();
    }

    public function test_another_workspaces_scheduled_message_cannot_be_cancelled(): void
    {
        Queue::fake([SendScheduledWhatsappMessage::class]);
        $this->inbound($this->lead);
        $id = $this->schedule($this->lead, ['body' => 'لاحقًا', 'scheduled_for' => now()->addHours(2)->toIso8601String()])->assertCreated()->json('data.message.id');

        $b = $this->provisionTenant('Beta Co');
        $this->actingAs($b['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$id}/cancel")->assertNotFound();
        $this->assertSame('pending', LeadMessage::withoutGlobalScopes()->where('uuid', $id)->firstOrFail()->status->value);
    }

    public function test_the_sweep_puts_lost_timers_back_on_the_queue(): void
    {
        Queue::fake([SendScheduledWhatsappMessage::class, RunInboxAutoReply::class]);
        $this->inbound($this->lead);
        $at = now()->addHour();
        $this->schedule($this->lead, ['body' => 'لاحقًا', 'scheduled_for' => $at->toIso8601String()])->assertCreated();

        Queue::assertPushed(SendScheduledWhatsappMessage::class, 1);

        // Not yet due: the sweep leaves it to its own timer.
        $this->artisan('leadflow:sweep-inbox-messaging')->assertSuccessful();
        Queue::assertPushed(SendScheduledWhatsappMessage::class, 1);

        $this->travelTo($at->copy()->addMinutes(30));
        $this->artisan('leadflow:sweep-inbox-messaging')->assertSuccessful();
        Queue::assertPushed(SendScheduledWhatsappMessage::class, 2);
    }

    // --------------------------------------------------------------- bulk

    private function bulk(array $body, $as = null)
    {
        return $this->actingAs($as ?? $this->t['admin'])->postJson('/api/v1/inbox/bulk', $body);
    }

    public function test_bulk_actions_apply_the_single_action_rules_to_each_conversation(): void
    {
        $leads = collect(['0551110001', '0551110002', '0551110003'])->map(fn ($p) => $this->lead($this->t['tenant'], 'عميل '.$p, $p));
        $leads->each(fn ($l) => $this->inbound($l));
        $ids = $leads->pluck('uuid')->all();

        $this->bulk(['action' => 'read', 'ids' => $ids])->assertOk()->assertJsonPath('data.done', 3);
        $this->actingAs($this->t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.unread', 0);

        $this->bulk(['action' => 'unread', 'ids' => $ids])->assertOk();
        $this->actingAs($this->t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.unread', 3);

        $this->bulk(['action' => 'snooze', 'ids' => array_slice($ids, 0, 2), 'until' => now()->addDay()->toIso8601String()])->assertOk()->assertJsonPath('data.done', 2);
        $this->actingAs($this->t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.snoozed', 2);

        $this->bulk(['action' => 'close', 'ids' => $ids])->assertOk()->assertJsonPath('data.done', 3);
        $this->actingAs($this->t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.closed', 3);

        $this->bulk(['action' => 'reopen', 'ids' => $ids])->assertOk();
        $this->actingAs($this->t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.closed', 0);

        $this->bulk(['action' => 'snooze', 'ids' => $ids])->assertStatus(422);
        $this->bulk(['action' => 'read', 'ids' => []])->assertStatus(422);
        $this->bulk(['action' => 'read', 'ids' => array_fill(0, 101, 'x')])->assertStatus(422);
    }

    public function test_bulk_assign_follows_who_may_assign_and_never_crosses_a_workspace(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $manager = $this->makeUser($this->t['tenant'], Role::Manager);
        $mine = $this->lead($this->t['tenant'], 'لي', '0551110011');
        $mine->forceFill(['assigned_to' => $rep->id])->saveQuietly();
        $notMine = $this->lead($this->t['tenant'], 'ليس لي', '0551110012');
        $b = $this->provisionTenant('Beta Co');
        $foreign = $this->lead($b['tenant'], 'غريب', '0551110013');
        $ids = [$mine->uuid, $notMine->uuid, $foreign->uuid];

        // A rep sees only their own, and may not hand it on: nothing changes, and each id says why.
        $result = $this->bulk(['action' => 'assign', 'ids' => $ids, 'assigned_to' => $manager->uuid], $rep)->assertOk();
        $result->assertJsonPath('data.done', 0);
        $this->assertEqualsCanonicalizing(['forbidden', 'not_found', 'not_found'], array_column($result->json('data.skipped'), 'reason'));
        $this->assertSame($rep->id, $mine->fresh()->assigned_to);

        // A manager hands on what is in the workspace; another workspace's lead is not found even by its uuid.
        $this->bulk(['action' => 'assign', 'ids' => $ids, 'assigned_to' => $rep->uuid], $manager)->assertOk()->assertJsonPath('data.done', 2)->assertJsonPath('data.skipped.0.reason', 'not_found');
        $this->assertSame($rep->id, $notMine->fresh()->assigned_to);
        $this->assertNull($foreign->fresh()->assigned_to);

        // Nobody outside the workspace can be named as the new owner.
        $other = $this->makeUser($b['tenant'], Role::Sales);
        $this->bulk(['action' => 'assign', 'ids' => [$notMine->uuid], 'assigned_to' => $other->uuid], $manager)->assertStatus(422);
    }
}
