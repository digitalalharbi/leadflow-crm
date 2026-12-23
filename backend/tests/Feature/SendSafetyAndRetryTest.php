<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\TenantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What a person is told before sending, the double-tap guard, and sending a failed message again.
 * Meta is a faked HTTP client; nothing reaches a real provider.
 */
class SendSafetyAndRetryTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);

        $this->t = $this->provisionTenant('Safety Co');
        $this->connect($this->t['tenant']);
        $this->lead = $this->lead($this->t['tenant'], 'سلمان', '0551234567', 'salman@example.test');
    }

    private function connect($tenant): void
    {
        $this->asTenant($tenant, fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.random_int(1000, 9999)],
            'credentials' => ['access_token' => 'fake', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
    }

    private function lead($tenant, string $name, string $phone, ?string $email = null): Lead
    {
        return $this->asTenant($tenant, fn () => Lead::create([
            'full_name' => $name, 'first_name' => $name, 'phone' => $phone, 'email' => $email,
            'phone_normalized' => '+966'.substr($phone, 1),
        ]));
    }

    private function inbound(Lead $lead, $tenant): void
    {
        $this->asTenant($tenant, fn () => LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'body' => 'مرحبا', 'status' => 'received']));
    }

    private function failed(Lead $lead, $tenant, string $channel = 'whatsapp'): LeadMessage
    {
        return $this->asTenant($tenant, fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'user_id' => $this->t['admin']->id, 'direction' => 'outbound', 'channel' => $channel, 'body' => 'أهلًا', 'subject' => $channel === 'email' ? 'موضوع' : null,
            'status' => 'failed', 'failure_code' => 'transport_error', 'failure_reason' => 'timeout', 'provider' => 'whatsapp_cloud', 'tracking_token' => 'tok'.uniqid(),
        ]));
    }

    private function levels(array $json): array
    {
        return collect($json['data']['checks'])->pluck('level', 'key')->all();
    }

    public function test_preflight_reads_the_rules_and_changes_nothing(): void
    {
        $this->inbound($this->lead, $this->t['tenant']);
        $before = LeadMessage::withoutGlobalScopes()->count();
        $res = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'whatsapp', 'body' => 'أهلًا {{name}}'])->assertOk();

        $this->assertTrue($res->json('data.can_send'));
        $this->assertSame('ok', $this->levels($res->json())['opt_out']);
        $this->assertSame($before, LeadMessage::withoutGlobalScopes()->count());
    }

    public function test_an_opted_out_or_bounced_customer_is_a_block(): void
    {
        $this->lead->forceFill(['whatsapp_opt_out_at' => now(), 'email_bounced_at' => now()])->saveQuietly();

        $wa = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'whatsapp', 'body' => 'x'])->assertOk();
        $this->assertFalse($wa->json('data.can_send'));
        $this->assertSame('block', $this->levels($wa->json())['opt_out']);

        $mail = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'email', 'body' => 'x'])->assertOk();
        $this->assertSame('block', $this->levels($mail->json())['bounced']);
    }

    public function test_quiet_hours_are_a_warning_for_a_person_not_a_block(): void
    {
        $tz = 'Asia/Riyadh';
        $this->asTenant($this->t['tenant'], fn () => TenantSetting::query()->first()->forceFill([
            'timezone' => $tz, 'quiet_hours_enabled' => true,
            'quiet_hours_start' => now($tz)->subHour()->format('H:i'), 'quiet_hours_end' => now($tz)->addHours(2)->format('H:i'),
        ])->save());

        $res = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'email', 'body' => 'x'])->assertOk();

        $this->assertSame('warn', $this->levels($res->json())['quiet_hours']);
        $this->assertTrue($res->json('data.can_send'));
    }

    public function test_a_placeholder_with_nothing_to_fill_it_is_named(): void
    {
        $res = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'whatsapp', 'body' => 'مشروع {{project}} يا {{name}}'])->assertOk();

        $this->assertSame('warn', $this->levels($res->json())['placeholders']);
    }

    public function test_the_same_words_twice_by_a_person_in_a_moment_is_refused_and_foretold(): void
    {
        $this->inbound($this->lead, $this->t['tenant']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages", ['body' => 'عرض اليوم'])->assertCreated();

        $pre = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/preflight", ['channel' => 'whatsapp', 'body' => 'عرض اليوم'])->assertOk();
        $this->assertSame('block', $this->levels($pre->json())['duplicate']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages", ['body' => 'عرض اليوم'])->assertStatus(422);
        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->count());

        // Other words go.
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages", ['body' => 'عرض آخر'])->assertCreated();
    }

    public function test_a_failed_message_is_sent_again_and_the_press_is_counted_and_audited(): void
    {
        $this->inbound($this->lead, $this->t['tenant']);
        $row = $this->failed($this->lead, $this->t['tenant']);

        $res = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$row->uuid}/retry")->assertOk();

        $this->assertSame('sent', $res->json('data.message.status'));
        $this->assertNull($res->json('data.message.failure_reason'));
        $this->assertSame(1, $row->fresh()->context['manual_retries']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lead_message.retried']);
    }

    public function test_only_a_failed_message_can_be_retried_and_not_past_the_limit(): void
    {
        $this->inbound($this->lead, $this->t['tenant']);
        $sent = $this->asTenant($this->t['tenant'], fn () => LeadMessage::create(['lead_id' => $this->lead->id, 'direction' => 'outbound', 'channel' => 'whatsapp', 'body' => 'تم', 'status' => 'sent']));
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$sent->uuid}/retry")->assertStatus(422);

        $row = $this->failed($this->lead, $this->t['tenant']);
        $row->forceFill(['context' => ['manual_retries' => 3]])->saveQuietly();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$row->uuid}/retry")->assertStatus(422);
        $this->assertSame('failed', $row->fresh()->status->value);
    }

    public function test_a_customer_who_opted_out_since_is_not_written_to_again(): void
    {
        $row = $this->failed($this->lead, $this->t['tenant']);
        $this->lead->forceFill(['whatsapp_opt_out_at' => now()])->saveQuietly();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$row->uuid}/retry")->assertStatus(422);
        $this->assertSame('failed', $row->fresh()->status->value);
    }

    public function test_a_failed_email_is_sent_again_through_the_email_door(): void
    {
        $row = $this->failed($this->lead, $this->t['tenant'], 'email');

        $res = $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$row->uuid}/retry")->assertOk();

        $this->assertContains($res->json('data.message.status'), ['sent', 'pending']);
        $this->assertSame(1, $row->fresh()->context['manual_retries']);
    }

    public function test_one_workspace_cannot_preflight_or_retry_for_another(): void
    {
        $other = $this->provisionTenant('Other Co');
        $this->connect($other['tenant']);
        $theirLead = $this->lead($other['tenant'], 'ماجد', '0552223333');
        $theirs = $this->asTenant($other['tenant'], fn () => LeadMessage::create(['lead_id' => $theirLead->id, 'direction' => 'outbound', 'channel' => 'whatsapp', 'body' => 'س', 'status' => 'failed']));

        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$theirLead->uuid}/messages/preflight", ['channel' => 'whatsapp', 'body' => 'x'])->assertNotFound();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$theirLead->uuid}/messages/{$theirs->uuid}/retry")->assertNotFound();
        // Their message through my own lead is no more reachable.
        $this->actingAs($this->t['admin'])->postJson("/api/v1/leads/{$this->lead->uuid}/messages/{$theirs->uuid}/retry")->assertNotFound();
        $this->assertSame('failed', LeadMessage::withoutGlobalScopes()->find($theirs->id)->status->value);
    }
}
