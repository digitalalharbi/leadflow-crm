<?php

namespace Tests\Feature;

use App\Domain\Messaging\EmailGallery;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Services\Email\EmailSender;
use App\Services\Whatsapp\TemplateRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The branded gallery installs switched off and once, in a workspace's own data; a campaign reports only its own emails. */
class EmailGalleryAndCampaignResultsTest extends TestCase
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

    public function test_the_gallery_has_every_layout_in_both_languages_and_no_placeholder_survives_a_bare_lead(): void
    {
        $entries = EmailGallery::entries();
        $this->assertCount(count(EmailGallery::LAYOUTS) * count(EmailGallery::LANGUAGES), $entries);

        $bare = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => '0551230000', 'email' => 'bare@example.test', 'phone_normalized' => '+966551230000', 'status' => 'new']));

        foreach ($entries as $entry) {
            foreach ([$entry['body'], $entry['subject'], $entry['design']['heading']] as $text) {
                $out = $this->asTenant($this->a['tenant'], fn () => app(TemplateRenderer::class)->render($text, $bare->fresh()));
                $this->assertDoesNotMatchRegularExpression('/\{\{|\}\}/u', $out, $entry['key']);
                $this->assertStringNotContainsString('|', $out, $entry['key']);
            }
        }
    }

    public function test_installing_a_layout_writes_it_switched_off_once_and_only_for_this_company(): void
    {
        $this->actingAs($this->a['admin'])->postJson('/api/v1/message-templates/gallery/install', ['keys' => ['gallery_welcome_en', 'gallery_welcome_en', 'nope']])
            ->assertCreated()->assertJsonPath('data.installed', ['gallery_welcome_en']);
        $this->actingAs($this->a['admin'])->postJson('/api/v1/message-templates/gallery/install', ['keys' => ['gallery_welcome_en']])
            ->assertCreated()->assertJsonPath('data.installed', []);

        $mine = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::where('library_key', 'gallery_welcome_en')->first());
        $this->assertFalse($mine->is_active);
        $this->assertSame('en', $mine->language);

        // The other company sees the catalogue, but not this company's copy of it, and holds none of its own.
        $theirs = collect($this->actingAs($this->b['admin'])->getJson('/api/v1/message-templates/gallery')->assertOk()->json('data.entries'));
        $this->assertNull($theirs->firstWhere('key', 'gallery_welcome_en')['installed_id']);
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => MessageTemplate::where('library_key', 'gallery_welcome_en')->count()));
    }

    public function test_a_campaign_reports_only_its_own_emails_and_another_company_sees_none(): void
    {
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'Lead', 'email' => 'one@example.test', 'phone_normalized' => '+966500000111', 'status' => 'new']));
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً', 'body' => 'مرحباً']));

        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->json('data.campaign.uuid');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 1])->assertOk();

        // A rep writing the same template by hand to the same lead is not part of the campaign's result.
        $this->asTenant($this->a['tenant'], fn () => app(EmailSender::class)->sendSaved($lead->fresh(), $template));

        $row = $this->actingAs($this->a['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns.0');
        $this->assertSame(1, array_sum(array_intersect_key($row['delivery'], array_flip(['pending', 'sent', 'delivered', 'read', 'failed']))));
        $this->assertSame(2, LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->count());

        $this->assertCount(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/message-campaigns')->json('data.campaigns'));
    }
}
