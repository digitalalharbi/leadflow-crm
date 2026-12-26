<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionExecutor;
use App\Domain\Messaging\CampaignAudience;
use App\Domain\Messaging\ChannelHealth;
use App\Enums\Role;
use App\Jobs\RunMessageCampaign;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationRule;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use App\Services\Email\EmailSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A channel is down when its real sends keep being refused for a reason of its own set-up and none has gone through
 * since, and then automation and campaigns stop with the reason on the record. Nothing here reaches a provider.
 */
class ChannelTruthTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([RunScheduledAction::class]);
        $this->fakeMailer();
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');
    }

    private function lead(array $t, string $email = 'one@example.test'): Lead
    {
        static $n = 500;
        $n++;

        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'Lead '.$n, 'email' => $email, 'phone_normalized' => '+9665001'.$n, 'status' => 'contacted', 'assigned_to' => $t['admin']->id]));
    }

    /** One outbound email that ended as told: failed with a mail-login refusal, or went through. */
    private function send(array $t, Lead $lead, string $outcome, string $provider = 'smtp', ?\DateTimeInterface $at = null): void
    {
        $at ??= now()->subMinutes(5);

        $this->asTenant($t['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'email', 'provider' => $provider, 'body' => 'x', 'subject' => 's',
            'status' => $outcome === 'ok' ? 'sent' : 'failed',
            'sent_at' => $outcome === 'ok' ? $at : null,
            'failed_at' => $outcome === 'ok' ? null : $at,
            'failure_reason' => $outcome === 'ok' ? null : '535 5.7.8 Username and password not accepted',
        ]));
    }

    private function health(array $t, string $channel = 'email'): array
    {
        return $this->asTenant($t['tenant'], fn () => app(ChannelHealth::class)->read($channel));
    }

    private function card(array $t, string $key): array
    {
        $cards = $this->actingAs($t['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels');

        return collect($cards)->firstWhere('key', $key);
    }

    public function test_two_refused_mail_logins_with_nothing_sent_after_make_the_channel_down_and_the_card_says_why(): void
    {
        $lead = $this->lead($this->a);
        $this->send($this->a, $lead, 'fail');
        $this->assertSame('ok', $this->health($this->a)['state'], 'one refusal is not a verdict');

        $this->send($this->a, $lead, 'fail');
        $h = $this->health($this->a);
        $this->assertSame('down', $h['state']);
        $this->assertSame('mail_credentials', $h['group']);
        $this->assertSame(2, $h['failures']);

        $this->asTenant($this->a['tenant'], fn () => AutomationRule::create([
            'name' => 'بريد ترحيب', 'trigger' => 'lead.created', 'is_enabled' => true, 'mode' => 'auto', 'priority' => 1,
            'conditions' => [], 'actions' => [['type' => 'send_email']],
        ]));

        $card = $this->card($this->a, 'email');
        $this->assertSame('failing', $card['status']);
        $this->assertSame('mail_credentials', $card['send_down']['group']);
        // The workspace's own starter rules count too; the number is the switched-on rules that have an email step.
        $expected = $this->asTenant($this->a['tenant'], fn () => AutomationRule::where('is_enabled', true)->get()
            ->filter(fn ($r) => collect($r->actions)->contains(fn ($x) => ($x['type'] ?? null) === 'send_email'))->count());
        $this->assertGreaterThanOrEqual(1, $expected);
        $this->assertSame(['rules' => $expected, 'campaigns' => 0], $card['send_down']['holds']);
    }

    public function test_one_message_that_goes_through_afterwards_heals_the_channel(): void
    {
        $lead = $this->lead($this->a);
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(20));
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(19));
        $this->assertSame('down', $this->health($this->a)['state']);

        $this->send($this->a, $lead, 'ok', at: now()->subMinutes(2));

        $this->assertSame('ok', $this->health($this->a)['state']);
    }

    public function test_sandbox_sends_never_count(): void
    {
        $lead = $this->lead($this->a);
        foreach ([1, 2, 3] as $i) {
            $this->send($this->a, $lead, 'fail', provider: 'mock');
            $this->send($this->a, $lead, 'fail', provider: 'log');
        }

        $this->assertSame('ok', $this->health($this->a)['state']);
    }

    public function test_one_workspaces_refused_mail_never_stops_another_workspaces_channel(): void
    {
        $leadA = $this->lead($this->a);
        $this->send($this->a, $leadA, 'fail');
        $this->send($this->a, $leadA, 'fail');

        $this->assertSame('down', $this->health($this->a)['state']);
        $this->assertSame('ok', $this->health($this->b)['state']);

        $card = $this->card($this->b, 'email');
        $this->assertNull($card['send_down'] ?? null);
        $this->assertNotSame('failing', $card['status'] ?? null);
    }

    public function test_automation_skips_an_email_step_while_the_channel_is_down_and_probes_after_the_wait(): void
    {
        $lead = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'تذكير', 'subject' => 'تذكير', 'body' => 'مرحبًا', 'channel' => 'email', 'purpose' => 'reminder', 'is_active' => true]));
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(3));
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(2));

        $before = LeadMessage::withoutGlobalScopes()->count();
        $result = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'send_email']));

        $this->assertStringContainsString('متوقف', $result['description']);
        $this->assertSame($before, LeadMessage::withoutGlobalScopes()->count(), 'nothing was queued');

        // Past the wait the channel is still down, but one attempt may go as a probe.
        $this->assertTrue($this->health($this->a)['blocking']);
        $this->travel(ChannelHealth::PROBE_MINUTES + 5)->minutes();
        $fresh = $this->health($this->a);
        $this->assertSame('down', $fresh['state']);
        $this->assertFalse($fresh['blocking']);
    }

    public function test_a_campaign_waits_with_the_reason_while_mail_is_down_and_goes_out_once_it_heals(): void
    {
        $lead = $this->lead($this->a, 'target@example.test');
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً', 'body' => 'مرحباً']));
        $this->send($this->a, $this->lead($this->a, 'old@example.test'), 'fail');
        $this->send($this->a, $lead, 'fail');

        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        $count = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns/audience', [])->json('data.count');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => $count])->assertOk();
        $campaign = MessageCampaign::withoutGlobalScopes()->where('uuid', $uuid)->first();
        $sent = LeadMessage::withoutGlobalScopes()->where('message_campaign_id', $campaign->id)->count();

        $run = fn () => (new RunMessageCampaign($campaign->id, $this->a['tenant']->id))->handle(app(TenantContext::class), app(CampaignAudience::class), app(EmailSender::class));
        $run();

        $held = $campaign->fresh();
        $this->assertSame('scheduled', $held->status);
        $this->assertSame('mail_credentials', $held->filters['_held']['reason']);
        $this->assertTrue($held->scheduled_at->isFuture());
        $this->assertSame($sent, LeadMessage::withoutGlobalScopes()->where('message_campaign_id', $campaign->id)->count(), 'nobody was written to');

        // The channel heals (a message goes through): the next run takes it and clears the hold.
        $this->send($this->a, $lead, 'ok', at: now()->addSecond());
        $held->forceFill(['scheduled_at' => now()->subMinute()])->save();
        $run();

        $done = $campaign->fresh();
        $this->assertContains($done->status, ['done', 'sending']);
        $this->assertArrayNotHasKey('_held', (array) $done->filters);
    }

    public function test_after_the_wait_only_one_step_goes_as_the_probe(): void
    {
        $one = $this->lead($this->a, 'p1@example.test');
        $two = $this->lead($this->a, 'p2@example.test');
        $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'تذكير', 'subject' => 'تذكير', 'body' => 'مرحبًا', 'channel' => 'email', 'purpose' => 'reminder', 'is_active' => true]));
        $this->send($this->a, $one, 'fail', at: now()->subMinutes(3));
        $this->send($this->a, $one, 'fail', at: now()->subMinutes(2));
        $this->travel(ChannelHealth::PROBE_MINUTES + 5)->minutes();

        $run = fn (Lead $l) => $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($l->fresh(), ['type' => 'send_email']));

        $first = $run($one);
        $second = $run($two);

        $this->assertStringNotContainsString('متوقف', $first['description'], 'the probe goes');
        $this->assertStringContainsString('متوقف', $second['description'], 'the rest wait for the probe to land');
    }

    public function test_a_source_that_stopped_reading_is_failing_on_the_card_with_its_last_success_and_whose_move_it_is(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv', 'ad_account_id' => 'acc'],
            'last_synced_at' => now()->subHours(3),
        ]));

        $card = $this->card($this->a, 'tiktok');

        $this->assertSame('failing', $card['status']);
        $this->assertSame('read_late', $card['sync']['reason']);
        $this->assertSame('owner', $card['sync']['actor']);
        $this->assertNotNull($card['sync']['last_success_at']);
        // Another workspace has no such source: its board knows nothing of it.
        $this->assertNull(collect($this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub')->json('data.channels'))->firstWhere('key', 'tiktok')['sync'] ?? null);
    }

    public function test_the_email_card_says_when_replies_cannot_come_back(): void
    {
        config(['services.email_inbound.domain' => null]);
        $this->assertSame(['possible' => false, 'via' => null], $this->card($this->a, 'email')['receive']);

        config(['services.email_inbound.domain' => 'in.example.test']);
        $this->assertSame(['possible' => true, 'via' => 'inbound_domain'], $this->card($this->a, 'email')['receive']);
    }

    /** Link, fail, stop what depends on it, heal: the whole story through the hub, automation and a campaign. */
    public function test_the_integration_journey_from_working_to_failing_to_stopped_to_healed(): void
    {
        $lead = $this->lead($this->a, 'story@example.test');
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً', 'body' => 'مرحباً', 'purpose' => 'reminder', 'is_active' => true]));
        $this->send($this->a, $lead, 'ok', at: now()->subHours(2));
        $this->assertNotSame('failing', $this->card($this->a, 'email')['status']);

        // 1. The login is refused twice: the card says why and whose move it is.
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(4));
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(3));
        $card = $this->card($this->a, 'email');
        $this->assertSame('failing', $card['status']);
        $this->assertSame('owner', $card['send_down']['actor']);

        // 2. What depends on it stops, with the reason.
        $step = $this->asTenant($this->a['tenant'], fn () => app(ActionExecutor::class)->execute($lead->fresh(), ['type' => 'send_email']));
        $this->assertStringContainsString('متوقف', $step['description']);

        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        $count = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns/audience', [])->json('data.count');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => $count])->assertOk();
        $campaign = MessageCampaign::withoutGlobalScopes()->where('uuid', $uuid)->first();
        $run = fn () => (new RunMessageCampaign($campaign->id, $this->a['tenant']->id))->handle(app(TenantContext::class), app(CampaignAudience::class), app(EmailSender::class));
        $run();
        $this->assertSame('scheduled', $campaign->fresh()->status);
        $this->assertSame(1, $this->card($this->a, 'email')['send_down']['holds']['campaigns']);

        // 3. A message goes through (a person sent one): the channel heals and the card is clean again.
        $this->send($this->a, $lead, 'ok', at: now()->addSecond());
        $this->assertNull($this->card($this->a, 'email')['send_down'] ?? null);

        // 4. The held campaign runs on its next turn and the hold is gone.
        $campaign->fresh()->forceFill(['scheduled_at' => now()->subMinute()])->save();
        $run();
        $this->assertContains($campaign->fresh()->status, ['done', 'sending']);
        $this->assertArrayNotHasKey('_held', (array) $campaign->fresh()->filters);
    }

    public function test_each_failing_card_carries_one_recommended_action_with_whose_move_and_whether_it_needs_approval(): void
    {
        // Both sources exist before the first read: the health report holds a workspace's integrations for the length of a process.
        // A source nobody has read for hours: retry, the admin's move, not sensitive.
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => 'tiktok', 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv', 'ad_account_id' => 'acc'], 'last_synced_at' => now()->subHours(3),
        ]));
        // A refused grant: connecting again changes access, so it is sensitive.
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::ERROR, 'is_active' => true,
            'credentials' => ['access_token' => 'tok'], 'last_error' => 'Token expired (401)',
        ]));
        // A refused mail login: the platform owner's to fix, never sensitive, no workspace role named.
        $lead = $this->lead($this->a);
        $this->send($this->a, $lead, 'fail');
        $this->send($this->a, $lead, 'fail');
        $mail = $this->card($this->a, 'email')['recommended'];
        $this->assertSame(['fix_channel', 'mail_credentials', false], [$mail['action'], $mail['reason'], $mail['sensitive']]);

        $tiktok = $this->card($this->a, 'tiktok')['recommended'];
        $this->assertSame(['retry_sync', 'read_late', 'admin', false], [$tiktok['action'], $tiktok['reason'], $tiktok['owner_role'], $tiktok['sensitive']]);

        // A refused grant: connecting again changes access, so it is sensitive.
        $meta = $this->card($this->a, 'meta')['recommended'];
        $this->assertSame(['reconnect_channel', true], [$meta['action'], $meta['sensitive']]);

        // A healthy workspace is told nothing, and another workspace never sees these.
        $this->assertNull($this->card($this->b, 'email')['recommended']);
        $this->assertNull($this->card($this->b, 'tiktok')['recommended'] ?? null);
    }

    public function test_recommended_never_shows_another_workspaces_failure(): void
    {
        $lead = $this->lead($this->a);
        $this->send($this->a, $lead, 'fail');
        $this->send($this->a, $lead, 'fail');
        $this->assertNotNull($this->card($this->a, 'email')['recommended']);

        $cards = $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels');

        $this->assertSame([], collect($cards)->filter(fn ($c) => ($c['recommended'] ?? null) !== null || ($c['send_down'] ?? null) !== null)->pluck('key')->all());
    }

    public function test_the_hubs_recommendation_goes_through_the_recommended_action_contract_and_a_refused_connection_stays_sensitive(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::ERROR, 'is_active' => true,
            'credentials' => ['access_token' => 'tok'], 'last_error' => 'Token expired (401)',
        ]));
        $rec = $this->card($this->a, 'meta')['recommended'];

        // The card's own payload is accepted as it is, with no lead metric.
        $made = $this->actingAs($this->a['admin'])->postJson('/api/v1/recommended-actions', $rec + ['reason' => 'grant_refused'])->assertCreated()->json('data.action');
        $this->assertSame('reconnect_channel', $made['action']);
        $this->assertTrue($made['sensitive']);
        $this->assertNull($made['metric']);

        // A sales rep neither sees nor approves it; the admin does, and the other workspace never sees it.
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson("/api/v1/recommended-actions/{$made['id']}/approve")->assertForbidden();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/recommended-actions/{$made['id']}/approve")->assertNotFound();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/recommended-actions/{$made['id']}/approve")->assertOk()->assertJsonPath('data.action.status', 'approved');
    }

    public function test_the_recommended_step_is_only_sent_to_a_person_who_may_edit_integrations(): void
    {
        $lead = $this->lead($this->a);
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(10));
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(9));
        $this->assertSame('fix_channel', $this->card($this->a, 'email')['recommended']['action']);

        // Marketing may view integrations but not edit them: the board still tells the truth, but proposes nothing to them.
        $marketing = $this->makeUser($this->a['tenant'], Role::MarketingManager);
        $card = collect($this->actingAs($marketing)->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', 'email');
        $this->assertNull($card['recommended']);

        // And the other workspace's admin never gets this workspace's step.
        $other = collect($this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data.channels'))->firstWhere('key', 'email');
        $this->assertNull($other['recommended'] ?? null);
    }

    public function test_a_later_success_clears_the_stop_and_the_failing_status_but_the_counter_stays_as_its_own_alert(): void
    {
        $lead = $this->lead($this->a);
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(10));
        $this->send($this->a, $lead, 'fail', at: now()->subMinutes(9));
        $this->assertSame('failing', $this->card($this->a, 'email')['status']);

        $this->send($this->a, $lead, 'ok', at: now()->subMinutes(2));
        $card = $this->card($this->a, 'email');

        // The owner's rule: the channel reads healthy once a send goes through, and the two old refusals stay counted and listed.
        $this->assertNotSame('failing', $card['status']);
        $this->assertNull($card['send_down']);
        $this->assertNull($card['recommended']);
        $this->assertSame(2, $card['failed']);
        $this->assertCount(2, $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/hub/failures?channel=email')->json('data.failures'));

        // A new refusal after the success counts again.
        $this->send($this->a, $lead, 'fail', at: now()->subMinute());
        $this->assertSame(3, $this->card($this->a, 'email')['failed']);
    }
}
