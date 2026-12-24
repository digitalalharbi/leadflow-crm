<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A campaign's delivery report, and "resend to the failed" that still waits for a person's approval. */
class CampaignDeliveryReportTest extends TestCase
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

    private function lead(array $t, string $email, string $platform = 'meta'): Lead
    {
        static $n = 500;
        $n++;

        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'Lead '.$n, 'email' => $email, 'phone_normalized' => '+9665001'.$n, 'status' => 'new', 'platform' => $platform]));
    }

    private function template(array $t): MessageTemplate
    {
        return $this->asTenant($t['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً {{name}}', 'body' => 'مرحباً {{name}}']));
    }

    /** Runs a campaign to three people from two sources and fails two of its emails. @return array{0:string,1:array<Lead>} */
    private function finishedCampaign(): array
    {
        $leads = [$this->lead($this->a, 'a1@example.test', 'meta'), $this->lead($this->a, 'a2@example.test', 'meta'), $this->lead($this->a, 'a3@example.test', 'snapchat')];
        $template = $this->template($this->a);

        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة الشتاء', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        // Three leads in one batch: this is the run the development lazy-loading guard used to break.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 3])->assertOk();

        $id = MessageCampaign::withoutGlobalScopes()->where('uuid', $uuid)->value('id');
        LeadMessage::withoutGlobalScopes()->where('message_campaign_id', $id)->whereIn('lead_id', [$leads[0]->id, $leads[2]->id])
            ->update(['status' => 'failed', 'failed_at' => now(), 'failure_reason' => 'SMTP error 421 service unavailable']);

        return [$uuid, $leads];
    }

    public function test_a_batch_of_several_leads_is_sent_without_tripping_the_lazy_loading_guard(): void
    {
        [$uuid] = $this->finishedCampaign();

        $this->assertSame(3, LeadMessage::withoutGlobalScopes()->whereNotNull('message_campaign_id')->count());
        $this->assertSame('done', $this->actingAs($this->a['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns.0.status'));
        $this->assertNotNull($uuid);
    }

    public function test_the_report_counts_steps_reasons_and_sources_of_this_campaign_only(): void
    {
        [$uuid] = $this->finishedCampaign();

        $r = $this->actingAs($this->a['admin'])->getJson("/api/v1/message-campaigns/{$uuid}/report")->assertOk()->json('data.report');

        $this->assertSame(3, $r['total']);
        $this->assertSame(2, $r['failed']);
        $this->assertSame(2, $r['resendable']);
        $this->assertSame('provider_error', $r['failures'][0]['group']);
        $this->assertSame(2, $r['failures'][0]['count']);
        $this->assertEqualsCanonicalizing([['platform' => 'meta', 'count' => 2, 'failed' => 1], ['platform' => 'snapchat', 'count' => 1, 'failed' => 1]], $r['sources']);
    }

    public function test_company_b_cannot_read_or_resend_company_a_campaign(): void
    {
        [$uuid] = $this->finishedCampaign();

        $this->actingAs($this->b['admin'])->getJson("/api/v1/message-campaigns/{$uuid}/report")->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->assertNotFound();
        $this->assertSame(0, MessageCampaign::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
    }

    public function test_a_rep_cannot_read_the_report_or_resend(): void
    {
        [$uuid] = $this->finishedCampaign();
        $rep = $this->makeUser($this->a['tenant']);

        $this->actingAs($rep)->getJson("/api/v1/message-campaigns/{$uuid}/report")->assertForbidden();
        $this->actingAs($rep)->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->assertForbidden();
    }

    public function test_resend_failed_only_drafts_and_nothing_goes_out_until_a_person_approves_the_count(): void
    {
        [$uuid, $leads] = $this->finishedCampaign();
        $before = LeadMessage::withoutGlobalScopes()->count();

        $res = $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->assertCreated();
        $draft = $res->json('data.campaign');
        $this->assertSame('draft', $draft['status']);
        $this->assertSame(2, $draft['audience_count']);
        $this->assertSame($before, LeadMessage::withoutGlobalScopes()->count());

        // Pressing again returns the draft already waiting, not a second one.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->assertOk()->assertJsonPath('data.campaign.uuid', $draft['uuid']);

        // A stale count is refused, as for every campaign.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$draft['uuid']}/approve", ['audience_count' => 3])->assertStatus(409);

        // One of the two opts out before approval: they are not written to, and the count the person saw no longer holds.
        $this->asTenant($this->a['tenant'], fn () => $leads[0]->forceFill(['email_opt_out_at' => now()])->saveQuietly());
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$draft['uuid']}/approve", ['audience_count' => 2])->assertStatus(409);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$draft['uuid']}/approve", ['audience_count' => 1])->assertOk();

        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $leads[2]->id)->whereNotNull('message_campaign_id')->where('status', '<>', 'failed')->count());
        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $leads[0]->id)->count());
    }

    public function test_a_person_already_reached_by_the_resend_is_not_offered_again(): void
    {
        [$uuid] = $this->finishedCampaign();
        $draft = $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->json('data.campaign.uuid');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$draft}/approve", ['audience_count' => 2])->assertOk();

        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->assertStatus(422);
        $this->assertSame(0, $this->actingAs($this->a['admin'])->getJson("/api/v1/message-campaigns/{$uuid}/report")->json('data.report.resendable'));
    }

    public function test_a_campaign_that_has_not_finished_cannot_be_resent(): void
    {
        $this->lead($this->a, 'x@example.test');
        $template = $this->template($this->a);
        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'مسودة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');

        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/resend-failed")->assertStatus(422);
    }
}
