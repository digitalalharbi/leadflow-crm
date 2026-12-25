<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Domain\Mail\OutboundEmail;
use App\Domain\Mail\Providers\SmtpMailer;
use App\Domain\Messaging\FailureReasons;
use App\Domain\Messaging\TemplateLibrary;
use App\Enums\Role;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationActionLog;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Services\Whatsapp\TemplateRenderer;
use App\Services\Whatsapp\WhatsappSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * The ready-made message library, WhatsApp approval, delivery tracking and failure reasons.
 *
 * Tenant isolation is proven by `test_one_workspace_never_sees_another_workspaces_library_templates_or_delivery`.
 * Nothing here reaches a real provider: Http is faked or refused, the mailer is the fake one.
 */
class MessagingLibraryAndDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([RunScheduledAction::class]);
        $this->a = $this->provisionTenant('Library A');
        $this->b = $this->provisionTenant('Library B');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'سعد الحربي', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5),
            'email' => 'saad'.self::uniqueDigits(6).'@example.com', 'status' => 'contacted', 'assigned_to' => $t['admin']->id,
        ], $attributes)));
    }

    private function message(array $t, Lead $lead, array $attributes): LeadMessage
    {
        return $this->asTenant($t['tenant'], fn () => LeadMessage::create(array_merge([
            'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'whatsapp', 'provider' => 'whatsapp_cloud',
            'message_type' => 'template', 'body' => 'x', 'status' => 'sent', 'sent_at' => now(),
        ], $attributes)));
    }

    private function connectWhatsapp(array $t): void
    {
        $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'whatsapp', 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.self::uniqueDigits(4)], 'credentials' => ['access_token' => 't', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
    }

    // ------------------------------------------------------------- the library

    public function test_the_library_covers_every_stage_in_both_channels_and_installs_switched_off_and_once(): void
    {
        $keys = array_column(TemplateLibrary::entries(), 'key');
        $this->assertCount(count(TemplateLibrary::STAGES) * 2, $keys);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/message-templates/library/install', ['keys' => $keys])->assertCreated()->assertJsonCount(14, 'data.installed');
        $again = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-templates/library/install', ['keys' => $keys])->assertCreated();
        $this->assertSame([], $again->json('data.installed'), 'installing twice writes nothing twice');

        $installed = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::whereNotNull('library_key')->get());
        $this->assertCount(14, $installed);
        $this->assertTrue($installed->every(fn ($t) => $t->is_active === false), 'nothing from the library is on until the workspace turns it on');
        $this->assertTrue($installed->where('channel.value', 'whatsapp')->every(fn ($t) => $t->approval_status === 'draft'));
    }

    public function test_no_library_message_sends_a_placeholder_to_a_lead_with_nothing_filled_in(): void
    {
        $bare = $this->lead($this->a, ['full_name' => '0551230000', 'email' => null]);

        foreach (TemplateLibrary::entries() as $entry) {
            $texts = [$entry['body'], (string) $entry['subject'], ...array_column((array) ($entry['design']['blocks'] ?? []), 'text'), (string) ($entry['design']['heading'] ?? '')];

            foreach ($texts as $text) {
                $out = $this->asTenant($this->a['tenant'], fn () => app(TemplateRenderer::class)->render($text, $bare->fresh()));
                $this->assertDoesNotMatchRegularExpression('/\{\{|\}\}/u', $out, $entry['key']);
                $this->assertStringNotContainsString('|', $out, $entry['key'].' leaked a fallback separator');
            }
        }
    }

    public function test_a_fallback_fills_what_is_missing_and_a_stray_placeholder_never_survives(): void
    {
        $bare = $this->lead($this->a, ['full_name' => '0551230000']);
        $renderer = fn (string $t) => $this->asTenant($this->a['tenant'], fn () => app(TemplateRenderer::class)->render($t, $bare->fresh()));

        $this->assertSame('هلا بك', $renderer('هلا {{name|بك}}'));
        $this->assertSame('هلا بك', $renderer('هلا {{ name | بك }}'));
        $this->assertStringNotContainsString('{{', $renderer('رقم {{1}} و{{ غير_معروف }} و{{name'));
        $named = $this->lead($this->a, ['full_name' => 'خالد العتيبي']);
        $this->assertSame('هلا خالد', $this->asTenant($this->a['tenant'], fn () => app(TemplateRenderer::class)->render('هلا {{name|بك}}', $named->fresh())));
    }

    public function test_one_workspace_never_sees_another_workspaces_library_templates_or_delivery(): void
    {
        $this->actingAs($this->a['admin'])->postJson('/api/v1/message-templates/library/install', ['keys' => ['first_contact_whatsapp']])->assertCreated();
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::where('library_key', 'first_contact_whatsapp')->first());

        // B sees the catalogue, but not A's installation of it.
        $library = $this->actingAs($this->b['admin'])->getJson('/api/v1/message-templates/library')->assertOk();
        $this->assertNull(collect($library->json('data.entries'))->firstWhere('key', 'first_contact_whatsapp')['installed_id']);
        $this->assertSame([], array_values(array_filter($this->actingAs($this->b['admin'])->getJson('/api/v1/message-templates?all=1')->json('data.templates'), fn ($t) => $t['library_key'] !== null)));

        // B cannot reach A's template by its uuid, to approve it or anything else.
        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-templates/{$template->uuid}/approval", ['status' => 'approved'])->assertNotFound();

        // And B's delivery board does not count A's messages.
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, ['message_template_id' => $template->id]);
        $this->assertSame(1, $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery?channel=whatsapp')->json('data.channels.whatsapp.total'));
        $mine = $this->actingAs($this->b['admin'])->getJson('/api/v1/messaging/delivery')->assertOk();
        $this->assertSame(0, $mine->json('data.channels.whatsapp.total'));
        $this->assertSame([], $mine->json('data.templates'));
    }

    // ------------------------------------------------------------- approval

    private function metaTemplate(array $t, ?string $status): MessageTemplate
    {
        return $this->asTenant($t['tenant'], fn () => MessageTemplate::create([
            'name' => 'قالب '.self::uniqueDigits(4), 'body' => 'مرحبًا {{name|بك}}', 'channel' => 'whatsapp', 'is_active' => true,
            'meta_template_name' => 'welcome_ar', 'meta_language' => 'ar', 'meta_parameters' => ['name'], 'approval_status' => $status,
        ]));
    }

    public function test_approval_moves_through_its_steps_and_a_refusal_needs_a_reason(): void
    {
        $template = $this->metaTemplate($this->a, 'draft');
        $url = "/api/v1/message-templates/{$template->uuid}/approval";

        $this->actingAs($this->a['admin'])->postJson($url, ['status' => 'pending'])->assertOk()->assertJsonPath('data.template.approval_status', 'pending');
        $this->actingAs($this->a['admin'])->postJson($url, ['status' => 'rejected'])->assertStatus(422);
        $this->actingAs($this->a['admin'])->postJson($url, ['status' => 'rejected', 'reason' => 'المتغير في بداية النص'])->assertOk()
            ->assertJsonPath('data.template.approval_reason', 'المتغير في بداية النص')->assertJsonPath('data.template.can_start_conversation', false);
        $this->actingAs($this->a['admin'])->postJson($url, ['status' => 'approved'])->assertOk()
            ->assertJsonPath('data.template.approval_reason', null)->assertJsonPath('data.template.can_start_conversation', true);

        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson($url, ['status' => 'draft'])->assertForbidden();

        $plain = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'بلا ميتا', 'body' => 'x', 'channel' => 'whatsapp', 'is_active' => true]));
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-templates/{$plain->uuid}/approval", ['status' => 'approved'])->assertStatus(422);
    }

    public function test_changing_the_meta_name_sends_the_approval_back_to_draft(): void
    {
        $template = $this->metaTemplate($this->a, 'approved');

        $this->actingAs($this->a['admin'])->patchJson("/api/v1/message-templates/{$template->uuid}", ['meta_template_name' => 'other_name'])->assertOk()
            ->assertJsonPath('data.template.approval_status', 'draft');
    }

    public function test_only_an_approved_template_may_open_a_conversation_outside_the_window(): void
    {
        $this->connectWhatsapp($this->a);
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
        $lead = $this->lead($this->a);   // never wrote to us: outside the window

        foreach (['draft', 'pending', 'rejected'] as $status) {
            $template = $this->metaTemplate($this->a, $status);

            try {
                $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)->sendSaved($lead->fresh(), $template));
                $this->fail("{$status} must not be sent");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not approved', $e->getMessage());
            }
        }

        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->count()), 'a refused send leaves nothing on the customer\'s history');

        $approved = $this->metaTemplate($this->a, 'approved');
        $sent = $this->asTenant($this->a['tenant'], fn () => app(WhatsappSender::class)->sendSaved($lead->fresh(), $approved));
        $this->assertSame($approved->id, $sent->message_template_id, 'the message knows which template it came from');

        // Registered before approval was tracked: unknown, and it keeps working as it did.
        $legacy = $this->metaTemplate($this->a, null);
        $this->assertTrue($legacy->canStartConversation());
    }

    // ------------------------------------------------------------- delivery

    public function test_the_board_counts_what_happened_and_says_dash_where_a_provider_gives_no_signal(): void
    {
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, ['status' => 'read', 'delivered_at' => now(), 'read_at' => now()]);
        $this->message($this->a, $lead, ['status' => 'delivered', 'delivered_at' => now()]);
        $this->message($this->a, $lead, ['status' => 'failed', 'sent_at' => null, 'failed_at' => now(), 'failure_code' => '131047', 'failure_reason' => 'Re-engagement message']);
        $this->message($this->a, $lead, ['status' => 'sent', 'provider' => 'mock']);   // a demo send reached nobody

        $board = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery?days=7')->assertOk()->json('data.channels');

        $this->assertSame(3, $board['whatsapp']['total'], 'the mock provider is counted apart');
        $this->assertSame(1, $board['whatsapp']['simulated']);
        $this->assertSame(2, $board['whatsapp']['delivered']);
        $this->assertSame(1, $board['whatsapp']['read']);
        $this->assertSame(1, $board['whatsapp']['failed']);

        // Email has no delivery receipt: unknown, never zero. With nothing sent, nothing is claimed at all.
        $this->assertNull($board['email']['delivered']);
        $this->assertNull($board['email']['read']);
        $this->assertNull($board['email']['replied']);
        $this->assertSame(0, $board['email']['total']);
    }

    public function test_a_reply_after_the_message_counts_and_per_template_figures_are_kept(): void
    {
        $template = $this->metaTemplate($this->a, 'approved');
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, ['message_template_id' => $template->id, 'sent_at' => now()->subHour(), 'status' => 'delivered', 'delivered_at' => now()->subHour()]);
        $this->message($this->a, $lead, ['direction' => 'inbound', 'status' => 'received', 'sent_at' => null, 'provider' => 'whatsapp_cloud']);

        $data = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery')->json('data');

        $this->assertSame(1, $data['channels']['whatsapp']['replied']);
        $row = collect($data['templates'])->firstWhere('id', $template->uuid);
        $this->assertSame(['total' => 1, 'sent' => 1, 'replied' => 1, 'failed' => 0], array_intersect_key($row, array_flip(['total', 'sent', 'replied', 'failed'])));
    }

    public function test_replies_are_a_dash_with_a_reason_where_nothing_could_carry_one_back_and_a_real_zero_where_it_could(): void
    {
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, ['channel' => 'email', 'provider' => 'smtp', 'message_type' => 'email', 'sent_at' => now()->subHour()]);

        $email = fn () => $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery?channel=email')->assertOk()->json('data.channels.email');

        // No inbound address and no connected mailbox: "0 replied" would be a measurement gap, not a fact.
        config(['services.email_inbound.domain' => null]);
        $board = $email();
        $this->assertNull($board['replied']);
        $this->assertFalse($board['replies_measurable']);
        $this->assertSame('no_inbound_address', $board['replies_blocker']);

        // An inbound address exists: nobody answered is now a real zero.
        config(['services.email_inbound.domain' => 'in.example.test']);
        $board = $email();
        $this->assertSame(0, $board['replied']);
        $this->assertTrue($board['replies_measurable']);

        // A reply that was seen is always shown, with the figure equal to the rows behind it.
        config(['services.email_inbound.domain' => null]);
        $this->message($this->a, $lead, ['direction' => 'inbound', 'channel' => 'email', 'provider' => 'smtp', 'message_type' => 'email', 'status' => 'received', 'sent_at' => null]);
        $board = $email();
        $this->assertSame(1, $board['replied']);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => LeadMessage::query()->where('channel', 'email')->where('direction', 'inbound')->count()));
    }

    public function test_another_workspaces_inbound_reply_never_makes_this_workspaces_replies_measurable(): void
    {
        config(['services.email_inbound.domain' => null]);
        $leadB = $this->lead($this->b);
        $this->message($this->b, $leadB, ['direction' => 'inbound', 'channel' => 'email', 'provider' => 'smtp', 'message_type' => 'email', 'status' => 'received', 'sent_at' => null]);
        $leadA = $this->lead($this->a);
        $this->message($this->a, $leadA, ['channel' => 'email', 'provider' => 'smtp', 'message_type' => 'email', 'sent_at' => now()->subHour()]);

        $board = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery?channel=email')->json('data.channels.email');

        $this->assertNull($board['replied']);
        $this->assertFalse($board['replies_measurable']);
    }

    public function test_a_rep_sees_the_board_of_their_own_leads_only(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id]);
        $theirs = $this->lead($this->a, ['assigned_to' => $this->a['admin']->id]);
        $this->message($this->a, $mine, []);
        $this->message($this->a, $theirs, []);
        $this->message($this->a, $theirs, []);

        $this->assertSame(1, $this->actingAs($rep)->getJson('/api/v1/messaging/delivery')->json('data.channels.whatsapp.total'));
        $this->assertSame(3, $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery')->json('data.channels.whatsapp.total'));
    }

    // ------------------------------------------------------------- reasons

    public function test_failures_are_grouped_by_whose_move_it_is(): void
    {
        $cases = [
            [null, 'Failed to authenticate on SMTP server with username "x"', 'mail_credentials', 'owner'],
            [null, 'WhatsApp is not connected for this workspace.', 'whatsapp_not_connected', 'admin'],
            [null, 'لا توجد ملفات لمشروع هذا العميل — لم يُرسل شيء.', 'no_project_files', 'admin'],
            ['131047', 'Re-engagement message', 'window_closed', 'admin'],
            ['131026', 'Message undeliverable', 'invalid_number', 'rep'],
            [null, 'This lead has asked not to receive WhatsApp messages.', 'opted_out', 'none'],
            ['gave_up', 'Connection timed out', 'provider_error', 'none'],
            [null, 'something nobody foresaw', 'other', 'none'],
        ];

        foreach ($cases as [$code, $why, $group, $actor]) {
            $got = FailureReasons::classify($code, $why);
            $this->assertSame([$group, $actor], [$got['group'], $got['actor']], $why);
        }

        // The same login failure is the workspace's own to fix when it brought its own mail server.
        $this->assertSame('admin', FailureReasons::classify(null, 'Failed to authenticate on SMTP server', true)['actor']);
        $this->assertSame(FailureReasons::SETUP, FailureReasons::kindOf('mail_credentials'));
        $this->assertSame(FailureReasons::CONSENT, FailureReasons::kindOf('opted_out'));
    }

    public function test_platform_mail_auth_failure_is_shown_as_an_owner_action_not_a_customer_error(): void
    {
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, ['channel' => 'email', 'provider' => 'platform', 'status' => 'failed', 'sent_at' => null, 'failed_at' => now(), 'failure_code' => 'rejected', 'failure_reason' => 'Failed to authenticate on SMTP server']);

        $failures = $this->actingAs($this->a['admin'])->getJson('/api/v1/messaging/delivery?channel=email')->json('data.channels.email.failures');

        $this->assertSame([['group' => 'mail_credentials', 'kind' => 'setup', 'actor' => 'owner', 'count' => 1]], array_map(fn ($f) => array_intersect_key($f, array_flip(['group', 'kind', 'actor', 'count'])), $failures));
    }

    // ------------------------------------------------------------- automation

    private function failedStep(array $t, Lead $lead, string $description, string $type = 'send_email'): void
    {
        $this->asTenant($t['tenant'], fn () => AutomationActionLog::create([
            'lead_id' => $lead->id, 'rule_name' => 'قاعدة', 'trigger' => 'lead.created', 'action_type' => $type,
            'channel' => 'email', 'mode' => 'auto', 'result' => 'failed', 'description' => $description, 'happened_at' => now(), 'action' => ['type' => $type],
        ]));
    }

    public function test_the_success_ring_counts_delivery_not_setup_gaps_and_the_gaps_are_listed_with_their_owner(): void
    {
        $lead = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            foreach (range(1, 4) as $i) {
                AutomationActionLog::create(['lead_id' => $lead->id, 'rule_name' => 'r', 'trigger' => 't', 'action_type' => 'notify', 'channel' => 'team', 'mode' => 'auto', 'result' => 'completed', 'happened_at' => now()]);
            }
        });
        $this->failedStep($this->a, $lead, 'لم يُرسل البريد: Failed to authenticate on SMTP server');
        $this->failedStep($this->a, $lead, 'لم يُرسل البريد: Failed to authenticate on SMTP server');
        $this->failedStep($this->a, $lead, 'لا توجد ملفات لمشروع هذا العميل — لم يُرسل شيء.', 'share_file');
        $this->failedStep($this->a, $lead, 'لم تُرسل الرسالة: WhatsApp is not connected for this workspace.', 'send_whatsapp');
        $this->failedStep($this->a, $lead, 'فشل الإجراء: Connection timed out');

        $summary = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/summary?days=7')->assertOk()->json('data');

        $this->assertSame(80, $summary['success_rate'], '4 of 5 attempts that could run, not 4 of 9');
        $this->assertSame(44, $summary['success_rate_with_setup']);
        $this->assertSame(['total' => 5, 'setup' => 4, 'consent' => 0, 'delivery' => 1], array_intersect_key($summary['failures'], array_flip(['total', 'setup', 'consent', 'delivery'])));
        $this->assertSame(['mail_credentials', 'owner', 2], [$summary['failures']['by_reason'][0]['group'], $summary['failures']['by_reason'][0]['actor'], $summary['failures']['by_reason'][0]['count']]);

        // The history reads by reason too, and says what to do.
        $history = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/history?result=failed&reason=no_project_files')->assertOk()->json('data.entries');
        $this->assertCount(1, $history);
        $this->assertSame(['group' => 'no_project_files', 'kind' => 'setup', 'actor' => 'admin'], $history[0]['reason']);

        // Another workspace's failures are not in this one's figures.
        $this->assertSame(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/summary?days=7')->json('data.failures.total'));
    }

    public function test_a_nurture_that_fell_back_to_email_says_so_and_is_logged_on_email(): void
    {
        $this->fakeMailer(true);
        $this->asTenant($this->a['tenant'], function () {
            MessageTemplate::create(['name' => 'رعاية واتساب', 'body' => 'مرحبًا', 'channel' => 'whatsapp', 'purpose' => 'nurture', 'is_active' => true]);
            MessageTemplate::create(['name' => 'رعاية بريد', 'subject' => 'متابعة', 'body' => 'مرحبًا', 'channel' => 'email', 'purpose' => 'nurture', 'is_active' => true]);
        });
        $lead = $this->lead($this->a);   // WhatsApp is not connected

        $result = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'start_nurture']));

        $this->assertTrue($result['ok']);
        $this->assertSame('email', $result['channel']);
        $this->assertStringContainsString('تعذّر واتساب', $result['description']);
        $this->assertStringContainsString('بالبريد', $result['description']);
    }

    public function test_a_person_taking_over_stops_the_templates_a_rule_would_send(): void
    {
        $this->fakeMailer(true);
        $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'تذكير', 'subject' => 's', 'body' => 'مرحبًا', 'channel' => 'email', 'purpose' => 'reminder', 'is_active' => true]));
        $lead = $this->lead($this->a);
        $lead->forceFill(['automation_state' => Lead::AUTOMATION_HANDED_OFF])->saveQuietly();

        $result = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'send_email', 'purpose' => 'reminder']));

        $this->assertSame('skipped', $result['result']);
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => LeadMessage::where('lead_id', $lead->id)->count()));
    }

    // ------------------------------------------------------------- the guard

    public function test_a_test_cannot_reach_a_real_customer(): void
    {
        // An HTTP provider with nothing faked: the client refuses instead of calling out.
        try {
            Http::get('https://graph.facebook.com/v20.0/anything');
            $this->fail('a stray request must be refused in tests');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('without a matching fake', $e->getMessage());
        }

        // A mail server login: refused by the guard, whatever the configuration says.
        config(['mail.mailers.smtp.host' => 'smtp.real-customer.example', 'mail.mailers.smtp.username' => 'u', 'mail.mailers.smtp.password' => 'p']);
        $result = (new SmtpMailer)->send(new OutboundEmail('a@b.example', 'A', 's', '<p>x</p>', 'x', 'f@b.example', 'F', 'id', []));
        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Blocked', (string) $result->error);

        // And the suite's own configuration cannot be pointed at a real mailer by an .env.
        $this->assertSame('array', config('mail.default'));
    }
}
