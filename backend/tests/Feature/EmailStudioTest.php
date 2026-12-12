<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\SendEmailMessage;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageTemplate;
use App\Services\Email\EmailManager;
use App\Services\Email\LeadEmailLayout;
use App\Services\Email\TrackedLinks;
use App\Services\Leads\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/** The words a customer reads are filled in, look like the company's, can wait for their time, and are all on one log. */
class EmailStudioTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    private FakeMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailer = $this->fakeMailer();
        $this->t = $this->provisionTenant('Studio Co');
        $this->lead = $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'غادة الحربي', 'email' => 'ghada@example.test', 'city' => 'جدة',
            'phone_normalized' => '+966500000001', 'status' => 'new', 'assigned_to' => $this->t['admin']->id,
        ]));
    }

    private function template(array $design = []): MessageTemplate
    {
        return $this->asTenant($this->t['tenant'], fn () => MessageTemplate::create([
            'name' => 'ترحيب مصمم', 'channel' => 'email', 'subject' => 'أهلاً {{name}}',
            'body' => 'مرحباً {{name}} من {{city}}.', 'design' => $design ?: null,
        ]));
    }

    private function send(array $payload)
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/leads/'.$this->lead->uuid.'/emails', $payload);
    }

    private function sent(): LeadMessage
    {
        return LeadMessage::withoutGlobalScopes()->where('channel', 'email')->latest('id')->firstOrFail();
    }

    public function test_what_the_screen_copied_from_a_template_is_still_filled_in(): void
    {
        $template = $this->template();

        $this->send(['template_uuid' => $template->uuid, 'subject' => $template->subject, 'body' => $template->body])->assertCreated();

        $this->assertSame('أهلاً غادة', $this->sent()->subject);
        $this->assertStringNotContainsString('{{', $this->sent()->body);
        $this->assertStringContainsString('من جدة', $this->sent()->body);
    }

    public function test_the_design_reaches_the_customer_escaped_and_with_a_tracked_button(): void
    {
        $template = $this->template(['accent' => '#7A1F5C', 'heading' => 'عرض لك يا {{name}} <b>', 'button_label' => 'احجز موعداً', 'button_url' => 'https://example.test/book']);

        $this->send(['template_uuid' => $template->uuid])->assertCreated();

        $html = $this->mailer->sent[0]->html;
        $this->assertStringContainsString('#7A1F5C', $html);
        $this->assertStringContainsString('عرض لك يا غادة &lt;b&gt;', $html);
        $this->assertStringContainsString('احجز موعداً', $html);
        $this->assertStringNotContainsString('href="https://example.test/book"', $html, 'the button is a tracked link');
    }

    public function test_an_email_can_wait_for_its_time_and_be_taken_back(): void
    {
        Queue::fake();
        $at = now()->addDay();

        $this->send(['subject' => 'غداً', 'body' => 'نلتقي', 'scheduled_for' => $at->toIso8601String()])->assertCreated();

        $message = $this->sent();
        $this->assertSame('pending', $message->status->value);
        Queue::assertPushed(SendEmailMessage::class);
        $this->assertCount(0, $this->mailer->sent);

        // A worker that picks it up early leaves it waiting.
        (new SendEmailMessage($message->id))->handle(app(EmailManager::class), app(TrackedLinks::class), app(ActivityLogger::class), app(TenantContext::class));
        $this->assertCount(0, $this->mailer->sent);

        $this->actingAs($this->t['admin'])->deleteJson('/api/v1/leads/'.$this->lead->uuid.'/emails/'.$message->uuid)->assertOk();
        $this->assertSame('failed', $this->sent()->status->value);
        $this->assertSame('cancelled', $this->sent()->failure_code);

        $this->travelTo($at->addMinute());
        (new SendEmailMessage($message->id))->handle(app(EmailManager::class), app(TrackedLinks::class), app(ActivityLogger::class), app(TenantContext::class));
        $this->assertCount(0, $this->mailer->sent, 'a cancelled email never leaves');
    }

    public function test_preview_shows_sample_values_and_a_test_goes_only_to_the_author(): void
    {
        $draft = ['subject' => 'أهلاً {{name}}', 'body' => "مشروع {{project}}\n<script>x</script>", 'design' => ['heading' => 'عنوان']];

        $preview = $this->actingAs($this->t['admin'])->postJson('/api/v1/message-templates/preview', $draft)->assertOk();
        $this->assertSame('أهلاً خالد', $preview->json('data.subject'));
        $this->assertStringContainsString('أبراج النخيل', $preview->json('data.html'));
        $this->assertStringNotContainsString('<script>', $preview->json('data.html'));

        $this->actingAs($this->t['admin'])->postJson('/api/v1/message-templates/test', $draft)->assertOk();
        $this->assertCount(1, $this->mailer->sent);
        $this->assertSame($this->t['admin']->email, $this->mailer->sent[0]->toEmail);
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
    }

    public function test_a_design_with_a_script_address_or_a_bad_colour_is_refused(): void
    {
        foreach ([['button_url' => 'javascript:alert(1)'], ['accent' => 'red;}</style>']] as $design) {
            $this->actingAs($this->t['admin'])->postJson('/api/v1/message-templates', [
                'name' => 'x', 'body' => 'y', 'channel' => 'email', 'design' => $design,
            ])->assertStatus(422);
        }
    }

    public function test_the_send_log_stays_inside_the_workspace_and_is_for_managers(): void
    {
        $this->send(['subject' => 'سجل', 'body' => 'نص'])->assertCreated();

        $this->actingAs($this->t['admin'])->getJson('/api/v1/email-messages')->assertOk()
            ->assertJsonPath('data.messages.0.subject', 'سجل')
            ->assertJsonPath('data.messages.0.to', 'ghada@example.test');

        $other = $this->provisionTenant('Other Co');
        $this->actingAs($other['admin'])->getJson('/api/v1/email-messages')->assertOk()->assertJsonCount(0, 'data.messages');
        $this->actingAs($other['admin'])->postJson('/api/v1/message-templates/preview', ['subject' => 's', 'body' => 'b', 'lead_uuid' => $this->lead->uuid])->assertNotFound();
        $this->actingAs($other['admin'])->deleteJson('/api/v1/leads/'.$this->lead->uuid.'/emails/'.$this->sent()->uuid)->assertNotFound();

        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->actingAs($rep)->getJson('/api/v1/email-messages')->assertForbidden();
    }

    public function test_extra_parts_render_in_order_filled_and_unsafe_ones_are_left_out(): void
    {
        $html = app(LeadEmailLayout::class)->render('<p>x</p>', ['blocks' => [
            ['type' => 'text', 'text' => '<script>alert(1)</script>'],
            ['type' => 'button', 'text' => 'احجز', 'url' => 'https://example.com/book'],
            ['type' => 'image', 'url' => 'javascript:alert(1)'],
            ['type' => 'button', 'text' => 'بلا رابط'],
        ]], null, 'شركة');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('بلا رابط', $html);
        $this->assertLessThan(strpos($html, 'احجز'), strpos($html, '&lt;script&gt;'));
    }
}
