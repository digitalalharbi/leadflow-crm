<?php

namespace Tests\Feature;

use App\Jobs\RunMessageCampaign;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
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
}
