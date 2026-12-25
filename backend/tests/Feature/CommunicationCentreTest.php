<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertKinds;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\IntegrationProvider;
use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Models\AutomationActionLog;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\LeadNote;
use App\Models\MessageTemplate;
use App\Services\Whatsapp\WhatsappProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The communication centre: one timeline per person, where each channel stands, and the rules every customer send
 * meets on the server — the 24-hour window, approved templates outside it, consent, the per-conversation limit and
 * the approval an assistant's proposed message waits for. Real senders, fake providers: nothing here reaches a person.
 */
class CommunicationCentreTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Comms A');
        $this->b = $this->provisionTenant('Comms B');
    }

    private function lead(array $t, string $name = 'سلمان المراسل', array $extra = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create($extra + [
            'full_name' => $name, 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
            'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New,
        ]));
    }

    private function message(array $t, Lead $lead, MessageChannel $channel, MessageDirection $dir, string $body, ?string $at = null): LeadMessage
    {
        return $this->asTenant($t['tenant'], function () use ($lead, $channel, $dir, $body, $at) {
            $m = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => $dir, 'channel' => $channel, 'provider' => 'mock', 'message_type' => 'text',
                'body' => $body, 'status' => $dir === MessageDirection::Inbound ? MessageStatus::Received : MessageStatus::Sent,
            ]);

            if ($at) {
                $m->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            }

            return $m;
        });
    }

    private function note(array $t, Lead $lead, string $body, ?string $at = null): LeadNote
    {
        return $this->asTenant($t['tenant'], function () use ($t, $lead, $body, $at) {
            $n = LeadNote::create(['lead_id' => $lead->id, 'user_id' => $t['admin']->id, 'body' => $body]);

            if ($at) {
                $n->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            }

            return $n;
        });
    }

    private function live(array $t, array $config = []): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '15550'.self::uniqueDigits(5)] + $config,
            'credentials' => ['access_token' => 'token-not-real-0123456789', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
    }

    // ------------------------------------------------------------ the timeline

    public function test_one_timeline_holds_whatsapp_email_and_notes_newest_first_and_every_chip_counts_its_list(): void
    {
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, MessageChannel::Whatsapp, MessageDirection::Outbound, 'واتساب أول', '2026-12-01 10:00:00');
        $this->note($this->a, $lead, 'ملاحظة داخلية', '2026-12-01 11:00:00');
        $this->message($this->a, $lead, MessageChannel::Email, MessageDirection::Inbound, 'ردّ بالبريد', '2026-12-01 12:00:00');
        $this->message($this->a, $lead, MessageChannel::Whatsapp, MessageDirection::Inbound, 'ردّ واتساب', '2026-12-01 13:00:00');

        $all = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline")->assertOk()->json('data');

        $this->assertSame(['message', 'message', 'note', 'message'], array_column($all['items'], 'type'));
        $this->assertSame('ردّ واتساب', $all['items'][0]['message']['body']);
        $this->assertSame('ملاحظة داخلية', $all['items'][2]['note']['body']);
        $this->assertSame(['all' => 4, 'whatsapp' => 2, 'email' => 1, 'note' => 1, 'action' => 0], $all['counts']);

        foreach (['all', 'whatsapp', 'email', 'note'] as $kind) {
            $list = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline?kind={$kind}")->assertOk()->json('data');
            $this->assertCount($all['counts'][$kind], $list['items'], "the {$kind} chip must equal the list it opens");
            $this->assertSame($all['counts'][$kind], $list['meta']['total']);
        }
    }

    public function test_the_timeline_pages_without_dropping_or_repeating_a_row(): void
    {
        $lead = $this->lead($this->a);

        foreach (range(1, 7) as $i) {
            $this->message($this->a, $lead, MessageChannel::Whatsapp, MessageDirection::Outbound, "m{$i}", "2026-12-01 10:0{$i}:00");
        }
        foreach (range(1, 3) as $i) {
            $this->note($this->a, $lead, "n{$i}", "2026-12-01 10:0{$i}:30");
        }

        $seen = [];
        foreach ([1, 2, 3, 4] as $page) {
            $r = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline?per_page=3&page={$page}")->json('data');
            foreach ($r['items'] as $item) {
                $seen[] = $item['type'] === 'note' ? $item['note']['id'] : $item['message']['id'];
            }
        }

        $this->assertCount(10, $seen);
        $this->assertCount(10, array_unique($seen));
    }

    public function test_another_workspace_cannot_read_a_timeline_even_with_the_exact_uuid(): void
    {
        $lead = $this->lead($this->a);
        $this->note($this->a, $lead, 'سرّ الشركة أ');

        $this->actingAs($this->b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline")->assertNotFound()->assertDontSee('سرّ الشركة أ');

        $mine = $this->lead($this->b, 'عميل ب');
        $body = $this->actingAs($this->b['admin'])->getJson("/api/v1/leads/{$mine->uuid}/timeline")->assertOk();
        $this->assertSame(0, $body->json('data.counts.all'));
    }

    public function test_actions_join_the_timeline_but_a_message_is_never_listed_twice_and_another_workspace_never_sees_them(): void
    {
        $lead = $this->lead($this->a);
        $this->note($this->a, $lead, 'ملاحظة', '2026-12-01 09:00:00');
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            foreach (['status_changed' => 'تغيّرت المرحلة', 'whatsapp_sent' => 'نسخة الرسالة', 'note_added' => 'نسخة الملاحظة', 'assigned' => 'أُسندت'] as $type => $text) {
                $row = LeadActivity::create(['lead_id' => $lead->id, 'user_id' => $this->a['admin']->id, 'type' => $type, 'description' => $text]);
                $row->forceFill(['created_at' => '2026-12-01 10:00:00'])->saveQuietly();
            }
        });

        $all = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline")->assertOk()->json('data');
        $this->assertSame(2, $all['counts']['action'], 'status change and assignment only; the mirrors of a message or note are left out');
        $this->assertSame(3, $all['counts']['all']);

        $list = $this->actingAs($this->a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline?kind=action")->assertOk()->json('data');
        $this->assertCount($all['counts']['action'], $list['items']);
        $this->assertSame(['action', 'action'], array_column($list['items'], 'type'));

        $this->actingAs($this->b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/timeline?kind=action")->assertNotFound()->assertDontSee('تغيّرت المرحلة');
    }

    public function test_a_rep_reads_only_the_timelines_of_the_leads_they_may_see(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $theirs = $this->lead($this->a, 'عميل المندوب', ['assigned_to' => $rep->id]);
        $others = $this->lead($this->a, 'عميل غيره');

        $this->actingAs($rep)->getJson("/api/v1/leads/{$theirs->uuid}/timeline")->assertOk();
        $this->assertContains($this->actingAs($rep)->getJson("/api/v1/leads/{$others->uuid}/timeline")->status(), [403, 404]);
    }

    // ---------------------------------------------------------- channel status

    public function test_a_workspace_without_credentials_is_waiting_for_them_and_never_looks_connected(): void
    {
        $this->asProductionDeployment();

        $r = $this->actingAs($this->a['admin'])->getJson('/api/v1/communications/channels')->assertOk()->json('data');

        $this->assertSame('not_connected', $r['whatsapp']['state']);
        $this->assertFalse($r['whatsapp']['can_send']);

        // A saved connection with half its credentials is waiting, not working.
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => ['phone_number_id' => '1555000999'], 'credentials' => [], 'is_active' => true,
        ]));

        $r = $this->actingAs($this->a['admin'])->getJson('/api/v1/communications/channels')->assertOk()->json('data');
        $this->assertSame(WhatsappProviderRegistry::AWAITING_CREDENTIALS, $r['whatsapp']['state']);
        $this->assertFalse($r['whatsapp']['can_send']);
        $this->assertSame('awaiting_credentials', $r['email']['state']);
        $this->assertFalse($r['email']['can_send']);
    }

    public function test_the_registry_names_the_provider_and_never_credits_it_with_what_it_has_not_shown(): void
    {
        $this->live($this->a);
        $r = $this->actingAs($this->a['admin'])->getJson('/api/v1/communications/channels')->assertOk()->json('data');

        $this->assertSame('configured', $r['whatsapp']['state']);
        $this->assertSame('whatsapp_cloud', $r['whatsapp']['provider']);
        $this->assertSame('conditional', $r['whatsapp']['capabilities']['referral_attribution']);
        $this->assertSame(24, $r['rules']['whatsapp_window_hours']);
        $this->assertTrue($r['rules']['template_only_outside_window']);

        $wsla = $this->asTenant($this->b['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['provider' => 'wsla'], 'credentials' => ['wsla_token' => 'wsla-token-not-real-123456'], 'is_active' => true,
        ]));
        $this->assertNotNull($wsla);
        $r = $this->actingAs($this->b['admin'])->getJson('/api/v1/communications/channels')->assertOk()->json('data');

        $this->assertSame('wsla', $r['whatsapp']['provider']);
        $this->assertSame('no', $r['whatsapp']['capabilities']['referral_attribution']);
        $this->assertSame('no', $r['whatsapp']['capabilities']['signed_webhook']);
        $this->assertSame(['whatsapp_cloud', 'wsla'], array_column($r['whatsapp']['catalogue'], 'provider'));
    }

    public function test_the_sandbox_is_labelled_as_one(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => [], 'credentials' => [], 'is_active' => true,
        ]));

        $r = $this->actingAs($this->a['admin'])->getJson('/api/v1/communications/channels')->assertOk()->json('data');

        $this->assertSame('sandbox', $r['whatsapp']['state']);
        $this->assertSame('mock', $r['whatsapp']['provider']);
        $this->assertSame('no', $r['whatsapp']['capabilities']['window_enforced']);
    }

    public function test_channel_status_is_the_callers_own_workspace(): void
    {
        $this->live($this->a);

        $b = $this->actingAs($this->b['admin'])->getJson('/api/v1/communications/channels')->assertOk()->json('data');
        $this->assertSame('not_connected', $b['whatsapp']['state']);
    }

    // ------------------------------------------------------- the channel rules

    public function test_free_text_outside_the_window_is_refused_and_nothing_leaves(): void
    {
        $this->live($this->a);
        Http::fake();
        $lead = $this->lead($this->a);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['body' => 'مرحبًا'])
            ->assertStatus(422)->assertSee('24-hour');

        Http::assertNothingSent();
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
    }

    public function test_outside_the_window_only_an_approved_template_goes_and_it_goes_as_a_template(): void
    {
        $this->live($this->a);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.T1']]])]);
        $lead = $this->lead($this->a);

        $unapproved = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'channel' => 'whatsapp', 'body' => 'أهلًا', 'is_active' => true]));
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['template_uuid' => $unapproved->uuid])->assertStatus(422);
        Http::assertNothingSent();

        $approved = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create([
            'name' => 'ترحيب معتمد', 'channel' => 'whatsapp', 'body' => 'أهلًا', 'is_active' => true,
            'meta_template_name' => 'welcome_v1', 'meta_language' => 'ar', 'meta_parameters' => [], 'approval_status' => 'approved',
        ]));
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['template_uuid' => $approved->uuid])->assertCreated();

        Http::assertSent(fn ($request) => ($request['type'] ?? null) === 'template' && ($request['template']['name'] ?? null) === 'welcome_v1');
    }

    public function test_a_customer_who_opted_out_is_never_messaged_on_either_channel(): void
    {
        $this->live($this->a);
        Http::fake();
        $lead = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], fn () => $lead->forceFill(['whatsapp_opt_out_at' => now(), 'email_opt_out_at' => now()])->saveQuietly());
        $this->message($this->a, $lead, MessageChannel::Whatsapp, MessageDirection::Inbound, 'مرحبا');

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['body' => 'x'])->assertStatus(422);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/emails", ['subject' => 's', 'body' => 'x'])->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->count(), 'only the customer\'s own message exists');
    }

    public function test_one_conversation_cannot_be_flooded(): void
    {
        config(['integrations.whatsapp.messages_per_lead_per_minute' => 2]);
        $this->live($this->a);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
        $lead = $this->lead($this->a);
        $this->message($this->a, $lead, MessageChannel::Whatsapp, MessageDirection::Inbound, 'مرحبا');

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['body' => 'واحد'])->assertCreated();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['body' => 'اثنان'])->assertCreated();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/messages", ['body' => 'ثلاثة'])->assertStatus(422);
    }

    // ------------------------------------------------------------ the approval

    private function key(): string
    {
        return $this->actingAs($this->a['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => ['app:read', 'app:write']])->assertCreated()->json('data.plain');
    }

    private function propose(string $key, array $arguments)
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$key)
            ->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'propose_message', 'arguments' => $arguments]])->assertOk();
    }

    public function test_an_assistants_message_waits_and_the_managers_are_told_once(): void
    {
        Http::fake();
        $lead = $this->lead($this->a);
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'أهلًا {{name}}', 'is_active' => true]));
        $key = $this->key();

        $this->propose($key, ['lead_id' => $lead->uuid, 'channel' => 'email', 'template_id' => $template->uuid]);
        $this->propose($key, ['lead_id' => $lead->uuid, 'channel' => 'email', 'template_id' => $template->uuid]);

        Http::assertNothingSent();
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());

        $alerts = DatabaseNotification::query()->where('tenant_id', $this->a['tenant']->id)->where('notifiable_id', $this->a['admin']->id)->get()
            ->filter(fn ($n) => ($n->data['kind'] ?? null) === 'message_approval_needed');
        $this->assertCount(1, $alerts, 'one alert per hour per lead, not one per proposal');
        $this->assertSame($lead->uuid, $alerts->first()->data['lead_id']);
        $this->assertSame('approval_needed', AlertKinds::categoryOf('message_approval_needed'));

        // The other workspace's admin heard nothing.
        $this->assertSame(0, DatabaseNotification::query()->where('notifiable_id', $this->b['admin']->id)->count());
    }

    public function test_approving_after_the_customer_opted_out_sends_nothing(): void
    {
        Http::fake();
        $lead = $this->lead($this->a);
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'ترحيب', 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'أهلًا', 'is_active' => true]));
        $reply = json_decode((string) $this->propose($this->key(), ['lead_id' => $lead->uuid, 'channel' => 'email', 'template_id' => $template->uuid])->json('result.content.0.text'), true);

        $this->asTenant($this->a['tenant'], fn () => $lead->forceFill(['email_opt_out_at' => now()])->saveQuietly());
        $this->actingAs($this->a['admin'])->postJson("/api/v1/automation/history/{$reply['id']}/approve")->assertOk();

        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count(), 'consent is read again at the moment of sending');
        $this->assertNotSame(AutomationActionLog::COMPLETED, AutomationActionLog::withoutGlobalScopes()->where('uuid', $reply['id'])->sole()->result);
    }

    // ------------------------------------------------------------ notifications

    public function test_a_customers_reply_alerts_the_owner_with_a_link_to_that_conversation_and_never_another_workspace(): void
    {
        $owner = $this->makeUser($this->a['tenant'], Role::Sales);
        $lead = $this->lead($this->a, extra: ['assigned_to' => $owner->id]);

        $this->asTenant($this->a['tenant'], fn () => ImportantAlerts::customerReplied($lead, 'whatsapp'));
        $this->asTenant($this->a['tenant'], fn () => ImportantAlerts::customerReplied($lead, 'whatsapp'));

        $mine = $this->actingAs($owner)->getJson('/api/v1/notifications?category=customer_reply')->assertOk()->json('data');
        $this->assertCount(1, $mine['notifications'], 'a second message within the half hour does not alert again');
        $this->assertSame("/leads/{$lead->uuid}?view=whatsapp", $mine['notifications'][0]['data']['link']);
        $this->assertSame('customer_reply', $mine['notifications'][0]['category']);
        $this->assertSame(1, $mine['counts']['category']['customer_reply']);

        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/notifications?category=customer_reply')->json('data.notifications'));
    }

    public function test_the_new_categories_can_be_chosen_per_person(): void
    {
        $prefs = $this->actingAs($this->a['admin'])->getJson('/api/v1/auth/notification-preferences')->assertOk()->json('data');
        $this->assertContains('customer_reply', $prefs['categories']);
        $this->assertContains('approval_needed', $prefs['categories']);

        $this->actingAs($this->a['admin'])->patchJson('/api/v1/auth/notification-preferences', ['alerts' => ['customer_reply' => 'off'], 'channels' => ['customer_reply' => ['in_app' => false]]])->assertOk()
            ->assertJsonPath('data.alerts.customer_reply', 'off')->assertJsonPath('data.channels.customer_reply.in_app', false);
    }

    public function test_the_communications_row_says_what_it_waits_for(): void
    {
        $items = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/readiness')->assertOk()->json('data.items'));
        $row = $items->firstWhere('key', 'communications');

        $this->assertNotNull($row);
        $this->assertSame('external_verification_required', $row['status']);
        $this->assertNotNull($row['blocker']);

        $this->live($this->a);
        $row = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/readiness')->json('data.items'))->firstWhere('key', 'communications');
        $this->assertNotSame('live_verified', $row['state'] ?? null, 'configured is never live');
    }
}
