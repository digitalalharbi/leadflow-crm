<?php

namespace Tests\Feature;

use App\Domain\Messaging\CampaignAudience;
use App\Domain\Messaging\CampaignFollowUps;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Jobs\RunMessageCampaign;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageCampaignStep;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Follow-up steps of an email campaign. A step only ever writes a DRAFT; nothing is sent until a person approves the
 * draft's audience. Fakes only: the mailer is faked and the queue is faked.
 * Tenant isolation: `test_another_workspaces_campaign_is_never_followed_up` proves workspace A's step never reads B's campaign.
 */
class CampaignFollowUpStepsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMailer();
        $this->a = $this->provisionTenant('Steps A');
        $this->b = $this->provisionTenant('Steps B');
    }

    private function template(array $t, string $name = 'قالب'): MessageTemplate
    {
        return $this->asTenant($t['tenant'], fn () => MessageTemplate::create(['name' => $name, 'channel' => 'email', 'subject' => 'أهلًا', 'body' => 'مرحبًا', 'purpose' => 'welcome', 'is_active' => true]));
    }

    /** A finished campaign that emailed one person; returns [campaign, lead]. */
    private function sentCampaign(array $t, bool $replied = false, int $finishedHoursAgo = 30): array
    {
        return $this->asTenant($t['tenant'], function () use ($t, $replied, $finishedHoursAgo) {
            $template = MessageTemplate::create(['name' => 'أول', 'channel' => 'email', 'subject' => 's', 'body' => 'b', 'purpose' => 'welcome', 'is_active' => true]);
            $campaign = MessageCampaign::create([
                'name' => 'حملة', 'message_template_id' => $template->id, 'status' => 'done', 'audience_count' => 1,
                'created_by' => $t['admin']->id, 'approved_at' => now()->subHours($finishedHoursAgo + 1), 'finished_at' => now()->subHours($finishedHoursAgo),
            ]);
            $lead = Lead::create(['full_name' => 'عميل', 'email' => self::uniqueDigits(6).'@customer.test', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);
            LeadMessage::create(['lead_id' => $lead->id, 'direction' => MessageDirection::Outbound, 'channel' => MessageChannel::Email, 'provider' => 'smtp', 'message_type' => 'email', 'body' => 'b', 'status' => MessageStatus::Sent, 'message_campaign_id' => $campaign->id]);
            if ($replied) {
                LeadMessage::create(['lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::Email, 'provider' => 'smtp', 'message_type' => 'email', 'body' => 'رد', 'status' => MessageStatus::Received]);
            }

            return [$campaign, $lead];
        });
    }

    private function setSteps(array $t, MessageCampaign $c, array $steps)
    {
        return $this->actingAs($t['admin'])->putJson('/api/v1/message-campaigns/'.$c->uuid.'/steps', ['steps' => $steps]);
    }

    public function test_a_due_step_writes_a_draft_for_who_has_not_answered_and_sends_nothing(): void
    {
        Queue::fake();
        [$campaign] = $this->sentCampaign($this->a);
        $this->asTenant($this->a['tenant'], fn () => $this->sentCampaignExtra($campaign, replied: true));
        $second = $this->template($this->a, 'متابعة');

        $this->setSteps($this->a, $campaign, [['template_uuid' => $second->uuid, 'delay_hours' => 24]])->assertOk()->assertJsonPath('data.campaign.steps.0.state', 'waiting');

        $r = app(CampaignFollowUps::class)->run();

        $this->assertSame(1, $r['drafted']);
        $draft = $this->asTenant($this->a['tenant'], fn () => MessageCampaign::where('filters->follow_up_of', $campaign->uuid)->first());
        $this->assertSame('draft', $draft->status);
        // One person was emailed and did not answer; the one who replied is left out.
        $this->assertSame(1, $draft->audience_count);
        Queue::assertNotPushed(RunMessageCampaign::class);
    }

    private function sentCampaignExtra(MessageCampaign $campaign, bool $replied): void
    {
        $lead = Lead::create(['full_name' => 'ردّ', 'email' => self::uniqueDigits(6).'@customer.test', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']);
        LeadMessage::create(['lead_id' => $lead->id, 'direction' => MessageDirection::Outbound, 'channel' => MessageChannel::Email, 'provider' => 'smtp', 'message_type' => 'email', 'body' => 'b', 'status' => MessageStatus::Sent, 'message_campaign_id' => $campaign->id]);
        if ($replied) {
            LeadMessage::create(['lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::Email, 'provider' => 'smtp', 'message_type' => 'email', 'body' => 'رد', 'status' => MessageStatus::Received]);
        }
    }

    public function test_a_step_waits_until_its_delay_has_passed_and_the_campaign_has_finished(): void
    {
        [$campaign] = $this->sentCampaign($this->a, finishedHoursAgo: 5);
        $this->setSteps($this->a, $campaign, [['template_uuid' => $this->template($this->a)->uuid, 'delay_hours' => 24]])->assertOk();

        $this->assertSame(0, app(CampaignFollowUps::class)->run()['drafted']);

        $this->asTenant($this->a['tenant'], fn () => MessageCampaign::whereKey($campaign->id)->update(['finished_at' => now()->subHours(25)]));
        $this->assertSame(1, app(CampaignFollowUps::class)->run()['drafted']);
        // Running again writes nothing new: the step is spent.
        $this->assertSame(0, app(CampaignFollowUps::class)->run()['drafted']);
    }

    public function test_a_step_with_nobody_left_is_skipped_not_drafted(): void
    {
        [$campaign] = $this->sentCampaign($this->a, replied: true);
        $this->setSteps($this->a, $campaign, [['template_uuid' => $this->template($this->a)->uuid, 'delay_hours' => 24]])->assertOk();

        $r = app(CampaignFollowUps::class)->run();

        $this->assertSame(['drafted' => 0, 'skipped' => 1], $r);
    }

    public function test_steps_are_limited_validated_and_locked_once_written(): void
    {
        [$campaign] = $this->sentCampaign($this->a);
        $t = $this->template($this->a)->uuid;
        $step = ['template_uuid' => $t, 'delay_hours' => 24];

        $this->setSteps($this->a, $campaign, [$step, $step, $step, $step])->assertStatus(422);
        $this->setSteps($this->a, $campaign, [['template_uuid' => $t, 'delay_hours' => 5]])->assertStatus(422);
        $this->setSteps($this->a, $campaign, [$step, ['template_uuid' => $t, 'delay_hours' => 72]])->assertOk()->assertJsonCount(2, 'data.campaign.steps');
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => MessageCampaignStep::count()));

        app(CampaignFollowUps::class)->run();
        $this->setSteps($this->a, $campaign, [$step])->assertStatus(422);
    }

    public function test_a_rep_cannot_set_steps(): void
    {
        [$campaign] = $this->sentCampaign($this->a);
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($rep)->putJson('/api/v1/message-campaigns/'.$campaign->uuid.'/steps', ['steps' => []])->assertForbidden();
    }

    public function test_another_workspaces_campaign_is_never_followed_up(): void
    {
        [$foreign] = $this->sentCampaign($this->b);

        $this->actingAs($this->a['admin'])->putJson('/api/v1/message-campaigns/'.$foreign->uuid.'/steps', ['steps' => []])->assertNotFound();

        // And a hand-written filter naming it counts nobody in workspace A.
        $count = $this->asTenant($this->a['tenant'], fn () => app(CampaignAudience::class)->size(['follow_up_of' => $foreign->uuid])['count']);
        $this->assertSame(0, $count);
    }
}
