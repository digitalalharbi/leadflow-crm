<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Jobs\SendEmailMessage;
use App\Jobs\SendScheduledWhatsappMessage;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\TenantSetting;
use App\Services\Email\EmailManager;
use App\Services\Email\TrackedLinks;
use App\Services\Leads\ActivityLogger;
use App\Services\Whatsapp\WhatsappSender;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A send that comes due inside the workspace's quiet hours waits for their end: same row, a visible reason, one send.
 * A person pressing send now is warned, never held. Fake WhatsApp only (a faked HTTP client).
 */
class QuietHoursDeferralTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);
        Queue::fake([SendScheduledWhatsappMessage::class]);

        $this->t = $this->provisionTenant('Quiet Co');
        $this->connect($this->t['tenant']);
        // The clock is frozen first, so the customer's message is inside the 24-hour window.
        $this->quiet($this->t['tenant']);
        $this->lead = $this->lead($this->t['tenant'], '0551234567');
    }

    private function connect($tenant): void
    {
        $this->asTenant($tenant, fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.random_int(1000, 9999)],
            'credentials' => ['access_token' => 'fake', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
    }

    private function lead($tenant, string $phone): Lead
    {
        return $this->asTenant($tenant, function () use ($phone) {
            $lead = Lead::create(['full_name' => 'عميل', 'first_name' => 'عميل', 'phone' => $phone, 'phone_normalized' => '+966'.substr($phone, 1), 'email' => 'c'.random_int(100, 999).'@example.com']);
            LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'body' => 'السلام عليكم', 'status' => 'received']);

            return $lead;
        });
    }

    /** Riyadh 21:00 to 08:00; the clock is frozen at 22:30 there. */
    private function quiet($tenant): void
    {
        $this->asTenant($tenant, fn () => TenantSetting::query()->first()->forceFill([
            'timezone' => 'Asia/Riyadh', 'quiet_hours_enabled' => true, 'quiet_hours_start' => '21:00', 'quiet_hours_end' => '08:00',
        ])->save());
        $this->travelTo(now('Asia/Riyadh')->setDate(2026, 12, 25)->setTime(22, 30)->utc());
    }

    private function scheduled(Lead $lead, $tenant, string $channel = 'whatsapp'): LeadMessage
    {
        return $this->asTenant($tenant, fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => $channel, 'provider' => $channel === 'email' ? 'smtp' : 'whatsapp_cloud',
            'message_type' => 'text', 'body' => 'تذكير', 'subject' => $channel === 'email' ? 'موضوع' : null, 'status' => 'pending', 'attempts' => 0,
            'tracking_token' => 'tok'.random_int(1000, 9999), 'scheduled_for' => now()->subMinute(),
            'send_spec' => ['kind' => 'text', 'scheduled_mode' => 'text'],
        ]));
    }

    private function deliver(LeadMessage $m): void
    {
        (new SendScheduledWhatsappMessage($m->id))->handle(app(WhatsappSender::class), app(TenantContext::class));
    }

    public function test_a_scheduled_whatsapp_due_in_quiet_hours_waits_visibly_and_goes_once_after(): void
    {
        $m = $this->scheduled($this->lead, $this->t['tenant']);

        $this->deliver($m);
        Http::assertNothingSent();
        $fresh = $m->fresh();
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame('quiet_hours', $fresh->context['deferred']['code']);
        // 08:00 in Riyadh is 05:00 UTC the next day.
        $this->assertSame('2026-12-26 05:00', $fresh->scheduled_for->utc()->format('Y-m-d H:i'));

        // The card says why and until when.
        $this->actingAs($this->t['admin'])->getJson("/api/v1/leads/{$this->lead->uuid}/messages")->assertOk()
            ->assertJsonPath('data.0.deferred.code', 'quiet_hours');

        // A worker coming early does not send it.
        $this->deliver($m);
        Http::assertNothingSent();

        $this->travelTo($fresh->scheduled_for->copy()->addMinute());
        $this->deliver($m);
        $this->deliver($m); // delivered twice: one send
        Http::assertSentCount(1);
        $this->assertSame('sent', $m->fresh()->status->value);
    }

    public function test_a_scheduled_email_due_in_quiet_hours_is_moved_not_dropped(): void
    {
        $m = $this->scheduled($this->lead, $this->t['tenant'], 'email');

        (new SendEmailMessage($m->id))->handle(app(EmailManager::class), app(TrackedLinks::class), app(ActivityLogger::class), app(TenantContext::class));

        $fresh = $m->fresh();
        $this->assertSame('pending', $fresh->status->value);
        $this->assertNull($fresh->failure_code);
        $this->assertSame('quiet_hours', $fresh->context['deferred']['code']);
        $this->assertTrue($fresh->scheduled_for->isFuture());
    }

    public function test_a_person_sending_now_is_warned_and_not_blocked(): void
    {
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'whatsapp', 'body' => 'مرحبا'])
            ->assertOk()->assertJsonFragment(['key' => 'quiet_hours', 'level' => 'warn']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages", ['body' => 'مرحبا'])->assertCreated();
        Http::assertSentCount(1);
    }

    public function test_another_workspace_without_quiet_hours_is_not_held_and_cannot_see_the_deferral(): void
    {
        $b = $this->provisionTenant('Open Co');
        $this->connect($b['tenant']);
        $leadB = $this->lead($b['tenant'], '0559990000');
        $messageB = $this->scheduled($leadB, $b['tenant']);
        $messageA = $this->scheduled($this->lead, $this->t['tenant']);

        $this->deliver($messageA);
        $this->deliver($messageB);

        $this->assertSame('pending', $messageA->fresh()->status->value);
        $this->assertSame('sent', $messageB->fresh()->status->value);

        // Tenant B cannot read tenant A's deferred message or lead.
        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$this->lead->uuid}/messages")->assertNotFound();
    }

    public function test_the_deferral_job_handlers_have_failed_methods(): void
    {
        $this->assertTrue(method_exists(SendScheduledWhatsappMessage::class, 'failed'));
        $this->assertTrue(method_exists(SendEmailMessage::class, 'failed'));
    }
}
