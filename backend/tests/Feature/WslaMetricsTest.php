<?php

namespace Tests\Feature;

use App\Enums\QualificationStatus;
use App\Events\LeadReplied;
use App\Models\Appointment;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingLink;
use App\Services\Whatsapp\Wsla\NormalizedWslaEvent;
use App\Services\Whatsapp\Wsla\WslaEventKind;
use App\Services\Whatsapp\Wsla\WslaPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The WhatsApp analytics block over a WSLA connection: clicks, unique senders, messages that really arrived, new conversations,
 * attributed with evidence, unattributed, human replies, qualified, appointments. "Not measured" is null (shown "—"); a real zero is 0.
 *
 * Tenant isolation: `test_another_workspaces_messages_never_enter_this_workspaces_numbers`.
 */
class WslaMetricsTest extends TestCase
{
    use RefreshDatabase;

    private const UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Version/17 Mobile Safari/604';

    private array $t;

    private array $other;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Metrics Wsla');
        $this->other = $this->provisionTenant('Metrics Other');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));
    }

    private function connect(array $t): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'whatsapp', 'name' => 'WhatsApp Business', 'status' => Integration::CONNECTED, 'config' => ['provider' => 'wsla'],
            'credentials' => ['wsla_token' => 'wsla-token-0123456789ABCDEF', 'wsla_webhook_secret' => str_repeat('A', 44)], 'is_active' => true,
        ]));
    }

    private function link(): array
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/links', [
            'name' => 'واتساب', 'channel' => 'snapchat', 'project_id' => $this->project->uuid,
            'destination_type' => 'whatsapp', 'whatsapp_number' => '0512345678', 'whatsapp_text' => 'مرحبا',
        ])->assertCreated()->json('data.link');
    }

    private function metrics(): array
    {
        return $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/whatsapp/metrics')->assertOk()->json('data');
    }

    private function message(Integration $i, string $id, string $phone, string $body = 'مرحبا'): string
    {
        return app(WslaPipeline::class)->handle($i, new NormalizedWslaEvent(WslaEventKind::IncomingMessage, $id, $phone, $body, 'text', null, null, null, null, null, false, now()->timestamp));
    }

    public function test_ten_clicks_and_no_messages_show_ten_clicks_and_zero_conversations_not_ten(): void
    {
        $this->connect($this->t);
        $link = $this->link();
        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders(['User-Agent' => self::UA])->get("/t/{$link['token']}")->assertRedirect();
        }

        $m = $this->metrics();

        $this->assertSame('connected', $m['availability']);
        $this->assertSame(10, $m['link_clicks']);
        $this->assertSame(0, $m['metrics']['inbound_messages']);
        $this->assertSame(0, $m['metrics']['unique_senders']);
        $this->assertSame(0, $m['metrics']['new_conversations']);
        $this->assertSame(['verified' => 0, 'inferred' => 0, 'unattributed' => 0], $m['metrics']['conversations']);
        $this->assertSame(0, $m['metrics']['human_replies']);
        $this->assertSame(0, $m['metrics']['qualified_leads']);
        $this->assertSame(0, $m['metrics']['appointments']);
    }

    public function test_without_a_connection_every_message_number_is_unavailable_and_clicks_are_still_counted(): void
    {
        $link = $this->link();
        $this->withHeaders(['User-Agent' => self::UA])->get("/t/{$link['token']}")->assertRedirect();

        $m = $this->metrics();

        $this->assertSame('unavailable', $m['availability']);
        $this->assertSame(1, $m['link_clicks']);
        foreach (['inbound_messages', 'unique_senders', 'new_conversations', 'accepted_leads', 'human_replies', 'qualified_leads', 'appointments'] as $key) {
            $this->assertNull($m['metrics'][$key], $key);
        }
    }

    public function test_verified_messages_conversations_attribution_qualified_and_appointments_are_each_their_own_number(): void
    {
        Event::fake([LeadReplied::class]);
        $integration = $this->connect($this->t);
        $link = $this->link();
        $ref = $this->asTenant($this->t['tenant'], fn () => TrackingLink::query()->where('token', $link['token'])->value('wa_ref'));
        $this->withHeaders(['User-Agent' => self::UA])->get("/t/{$link['token']}")->assertRedirect();
        $this->withHeaders(['User-Agent' => self::UA])->get("/t/{$link['token']}")->assertRedirect();

        $known = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone' => '0551234567', 'phone_normalized' => '+966551234567', 'project_id' => $this->project->id]));
        $this->asTenant($this->t['tenant'], fn () => $known->forceFill(['qualification_status' => QualificationStatus::Qualified])->saveQuietly());
        $this->asTenant($this->t['tenant'], fn () => Appointment::create(['lead_id' => $known->id, 'scheduled_at' => now()->addDay(), 'status' => 'confirmed']));

        // Two messages from one person with the link's own reference (one conversation, verified), one from a stranger with no
        // evidence (a conversation, unattributed, no lead), and the first message repeated (counted once).
        $this->message($integration, 'wamid.1', '966551234567', "أبغى تفاصيل\nRef: {$ref}");
        $this->message($integration, 'wamid.2', '966551234567', 'وين الموقع؟');
        $this->message($integration, 'wamid.3', '966566666666', 'السلام عليكم');
        $this->message($integration, 'wamid.1', '966551234567', "أبغى تفاصيل\nRef: {$ref}");

        $m = $this->metrics();

        $this->assertSame(2, $m['link_clicks']);
        $this->assertSame(3, $m['metrics']['inbound_messages']);
        $this->assertSame(2, $m['metrics']['unique_senders']);
        $this->assertSame(2, $m['metrics']['new_conversations']);
        $this->assertSame(['verified' => 1, 'inferred' => 0, 'unattributed' => 1], $m['metrics']['conversations']);
        $this->assertSame(1, $m['metrics']['qualified_leads']);
        $this->assertSame(1, $m['metrics']['appointments']);
        $this->assertSame(0, $m['metrics']['human_replies'], 'nobody on the team has answered yet');
        $this->assertSame(['message_ref' => 1, 'none' => 2], $m['by_basis']);
    }

    public function test_another_workspaces_messages_never_enter_this_workspaces_numbers(): void
    {
        Event::fake([LeadReplied::class]);
        $this->connect($this->t);
        $theirs = $this->connect($this->other);
        $this->message($theirs, 'wamid.OTHER', '966551234567');

        $m = $this->metrics();

        $this->assertSame(0, $m['metrics']['inbound_messages']);
        $this->assertSame(0, $m['metrics']['unique_senders']);
    }
}
