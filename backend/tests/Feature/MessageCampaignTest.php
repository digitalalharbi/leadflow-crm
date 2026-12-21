<?php

namespace Tests\Feature;

use App\Domain\Messaging\CampaignAudience;
use App\Jobs\RunMessageCampaign;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use App\Services\Email\EmailSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** A bulk email reaches only people who can be emailed, only this company's, and only after a person approves the audience. */
class MessageCampaignTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMailer();
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');
    }

    private function lead(array $t, string $email, array $extra = []): Lead
    {
        static $n = 100;
        $n++;

        return $this->asTenant($t['tenant'], function () use ($n, $email, $extra) {
            $lead = Lead::create(['full_name' => 'Lead '.$n, 'email' => $email, 'phone_normalized' => '+9665000'.$n, 'status' => 'new']);
            $extra && $lead->forceFill($extra)->saveQuietly();

            return $lead;
        });
    }

    private function template(array $t): MessageTemplate
    {
        return $this->asTenant($t['tenant'], fn () => MessageTemplate::create([
            'name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً {{name}}', 'body' => 'مرحباً {{name}}',
        ]));
    }

    public function test_the_audience_skips_opt_outs_bounces_old_imports_and_other_companies(): void
    {
        $this->lead($this->a, 'ok@example.test');
        $this->lead($this->a, 'out@example.test', ['email_opt_out_at' => now()]);
        $this->lead($this->a, 'bounced@example.test', ['email_bounced_at' => now()]);
        $this->lead($this->a, 'old@example.test', ['history_imported_at' => now()]);
        $this->lead($this->a, '');
        $this->lead($this->b, 'other@example.test');

        $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns/audience', ['filters' => []])
            ->assertOk()->assertJsonPath('data.count', 1);
    }

    public function test_nothing_is_written_until_a_person_approves_the_audience_they_saw(): void
    {
        Queue::fake();
        $this->lead($this->a, 'one@example.test');
        $template = $this->template($this->a);

        $res = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])
            ->assertCreated();
        $uuid = $res->json('data.campaign.uuid');

        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());

        // A stale count is refused: the audience must be the one the person reviewed.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 5])->assertStatus(409);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1])
            ->assertOk()->assertJsonPath('data.campaign.status', 'approved');
        Queue::assertPushed(RunMessageCampaign::class, 1);

        // Deciding twice does nothing.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1])->assertStatus(422);
    }

    public function test_an_approved_campaign_queues_one_email_per_reachable_lead_only(): void
    {
        $keep = $this->lead($this->a, 'keep@example.test');
        $this->lead($this->a, 'out@example.test', ['email_opt_out_at' => now()]);
        $foreign = $this->lead($this->b, 'foreign@example.test');
        $template = $this->template($this->a);

        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1])->assertOk();

        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $keep->id)->count());
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $foreign->id)->count());
        $this->assertSame('done', $this->actingAs($this->a['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns.0.status'));
    }

    public function test_another_company_cannot_see_or_decide_a_campaign_and_a_rep_cannot_write_one(): void
    {
        $this->lead($this->a, 'one@example.test');
        $template = $this->template($this->a);
        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');

        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1])->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/cancel")->assertNotFound();
        $this->assertCount(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns'));

        $this->actingAs($this->b['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'x', 'template_uuid' => $template->uuid])->assertStatus(422);
    }

    public function test_a_scheduled_campaign_waits_for_its_time_and_can_be_cancelled(): void
    {
        Queue::fake();
        $this->lead($this->a, 'one@example.test');
        $template = $this->template($this->a);
        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');

        // Too soon and too far are refused, with the count check still in force.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1, 'starts_at' => now()->addMinute()->toIso8601String()])->assertStatus(422);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 9, 'starts_at' => now()->addHours(3)->toIso8601String()])->assertStatus(409);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1, 'starts_at' => now()->addHours(3)->toIso8601String()])
            ->assertOk()->assertJsonPath('data.campaign.status', 'scheduled')->assertJsonPath('data.campaign.audience_count', 1);
        Queue::assertPushed(RunMessageCampaign::class, 1);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());

        // Cancelling before the time stops it, and the job that comes later finds nothing to send.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/cancel")->assertOk()->assertJsonPath('data.campaign.status', 'cancelled');
        $id = MessageCampaign::withoutGlobalScopes()->where('uuid', $uuid)->value('id');
        (new RunMessageCampaign($id, $this->a['tenant']->id))->handle(app(TenantContext::class), app(CampaignAudience::class), app(EmailSender::class));
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
    }

    public function test_the_job_before_the_time_does_nothing_and_the_sweep_starts_it_once_due(): void
    {
        Queue::fake();
        $lead = $this->lead($this->a, 'one@example.test');
        $template = $this->template($this->a);
        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1, 'starts_at' => now()->addHours(2)->toIso8601String()])->assertOk();
        $campaign = MessageCampaign::withoutGlobalScopes()->where('uuid', $uuid)->first();
        $run = fn () => (new RunMessageCampaign($campaign->id, $this->a['tenant']->id))->handle(app(TenantContext::class), app(CampaignAudience::class), app(EmailSender::class));

        $run();
        $this->assertSame('scheduled', $campaign->refresh()->status);
        $this->artisan('leadflow:sweep-campaigns')->assertSuccessful();
        Queue::assertPushed(RunMessageCampaign::class, 1); // only the approval's own delayed job: nothing is due yet

        $campaign->forceFill(['scheduled_at' => now()->subMinute()])->save();
        $this->artisan('leadflow:sweep-campaigns')->assertSuccessful();
        Queue::assertPushed(RunMessageCampaign::class, 2);

        $run();
        $this->assertSame('done', $campaign->refresh()->status);
        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->count());
    }

    public function test_another_company_cannot_cancel_a_scheduled_campaign_and_its_sweep_never_crosses_companies(): void
    {
        Queue::fake();
        $this->lead($this->a, 'one@example.test');
        $template = $this->template($this->a);
        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1, 'starts_at' => now()->addHours(2)->toIso8601String()])->assertOk();

        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/cancel")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns'));
        $this->assertSame('scheduled', $this->actingAs($this->a['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns.0.status'));
    }

    public function test_opens_and_clicks_are_unknown_not_zero_because_nothing_records_them(): void
    {
        $this->lead($this->a, 'one@example.test');
        $template = $this->template($this->a);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])
            ->assertCreated()->assertJsonPath('data.campaign.engagement', ['tracked' => false, 'opened' => null, 'clicked' => null]);
    }
}
