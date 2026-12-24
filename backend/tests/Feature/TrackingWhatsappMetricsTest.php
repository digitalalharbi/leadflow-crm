<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\WhatsappInboundMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lane D, the WhatsApp contract: a tap is never a message, and with no connection the message numbers are "unavailable", never 0.
 * Messages are counted only from the inbound path (or the labelled test simulation), deduped by message id.
 */
class TrackingWhatsappMetricsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Version/17 Mobile Safari/604';

    private array $t;

    private Project $project;

    private string $phoneNumberId = '1555000222';

    private string $appSecret = 'app-secret-for-metrics-tests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Wa Metrics Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));
    }

    private function waLink(string $channel = 'snapchat', string $name = 'واتساب'): array
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/links', [
            'name' => $name, 'channel' => $channel, 'project_id' => $this->project->uuid,
            'destination_type' => 'whatsapp', 'whatsapp_number' => '0512345678', 'whatsapp_text' => 'مرحبا',
        ])->assertCreated()->json('data.link');
    }

    private function tap(string $token): void
    {
        $this->withHeaders(['User-Agent' => self::PHONE_UA])->get("/t/{$token}")->assertRedirect();
    }

    private function metrics(array $query = []): array
    {
        return $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/whatsapp/metrics?'.http_build_query($query))->assertOk()->json('data');
    }

    private function connect($tenant = null, ?string $phoneNumberId = null): Integration
    {
        return $this->asTenant($tenant ?? $this->t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp Business', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => ['phone_number_id' => $phoneNumberId ?? $this->phoneNumberId, 'business_account_id' => '900900'],
            'credentials' => ['verify_token' => 'verify-x', 'app_secret' => $this->appSecret], 'is_active' => true,
        ]));
    }

    private function inbound(string $from, string $text, string $id, ?array $referral = null)
    {
        $message = ['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]];
        if ($referral) {
            $message['referral'] = $referral;
        }
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '900900', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '966500000001', 'phone_number_id' => $this->phoneNumberId],
            'contacts' => [['profile' => ['name' => 'عميل'], 'wa_id' => $from]], 'messages' => [$message],
        ]]]]]];
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return $this->call('POST', '/api/v1/integrations/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, $this->appSecret),
        ], $raw);
    }

    public function test_with_no_connection_message_numbers_are_unavailable_not_zero(): void
    {
        $link = $this->waLink();
        $this->tap($link['token']);

        $m = $this->metrics();
        $this->assertSame('unavailable', $m['availability']);
        $this->assertSame(1, $m['link_clicks']);
        $this->assertNull($m['metrics']['inbound_messages']);
        $this->assertNull($m['metrics']['unique_senders']);
        $this->assertNull($m['metrics']['new_conversations']);
        $this->assertNull($m['metrics']['human_replies']);
        $this->assertNull($m['metrics']['qualified_leads']);
        $this->assertNull($m['metrics']['appointments']);
    }

    public function test_ten_snapchat_and_five_tiktok_taps_never_show_as_fifteen_messages(): void
    {
        $snap = $this->waLink('snapchat', 'سناب');
        $tik = $this->waLink('tiktok', 'تيك توك');
        for ($i = 0; $i < 10; $i++) {
            $this->tap($snap['token']);
        }
        for ($i = 0; $i < 5; $i++) {
            $this->tap($tik['token']);
        }

        // Three simulated messages that carry the Snapchat link's reference, one that carries nothing.
        $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/whatsapp/simulate', ['link_id' => $snap['id'], 'with_reference' => 3, 'without_reference' => 1])
            ->assertCreated()->assertJsonPath('data.created', 4);

        $m = $this->metrics();
        $this->assertSame('test', $m['availability']);
        $this->assertSame(15, $m['link_clicks']);
        $this->assertSame(4, $m['metrics']['inbound_messages']);
        $this->assertSame(4, $m['metrics']['unique_senders']);
        // Simulated messages have no person behind them: what became of the people is not measured, so it is not 0.
        $this->assertNull($m['metrics']['qualified_leads']);
        $this->assertNull($m['metrics']['appointments']);
        $this->assertSame(3, $m['metrics']['conversations']['verified']);
        $this->assertSame(1, $m['metrics']['conversations']['unattributed']);

        $one = $this->metrics(['link_id' => $snap['id']]);
        $this->assertSame(10, $one['link_clicks']);
        $this->assertSame(3, $one['metrics']['inbound_messages']);
        $this->assertSame(0, $this->metrics(['link_id' => $tik['id']])['metrics']['inbound_messages']);
    }

    public function test_the_simulator_refuses_once_a_real_connection_exists_and_writes_no_lead(): void
    {
        $link = $this->waLink();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/whatsapp/simulate', ['link_id' => $link['id'], 'with_reference' => 1])->assertCreated();
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());

        $this->actingAs($this->t['admin'])->deleteJson('/api/v1/tracking/whatsapp/simulate')->assertOk()->assertJsonPath('data.deleted', 1);
        $this->assertSame('unavailable', $this->metrics()['availability']);
    }

    public function test_a_real_inbound_message_with_the_link_reference_is_attributed_and_deduped(): void
    {
        $link = $this->waLink();
        $integration = $this->connect();
        $this->assertNotNull($integration);

        $this->inbound('966551110001', "مرحبا\nRef: {$link['whatsapp']['ref']}", 'wamid.a1')->assertSuccessful();
        $this->inbound('966551110001', "مرحبا\nRef: {$link['whatsapp']['ref']}", 'wamid.a1')->assertSuccessful();
        $this->inbound('966551110002', 'السلام عليكم', 'wamid.a2')->assertSuccessful();

        $rows = WhatsappInboundMessage::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertCount(2, $rows, 'The same message id twice is one message.');
        $this->assertSame('verified', $rows[0]->attribution_status);
        $this->assertSame('message_ref', $rows[0]->attribution_basis);
        $this->assertSame('unattributed', $rows[1]->attribution_status);
        $this->assertTrue($rows[0]->is_test, 'Not live (no access token): the rows are labelled test.');
        $this->assertStringNotContainsString('551110001', json_encode($rows[0]->toArray()), 'No phone number in the ledger.');
    }

    public function test_a_provider_referral_is_verified_and_a_status_is_never_inbound(): void
    {
        $this->connect();
        $this->inbound('966551110003', 'مرحبا', 'wamid.r1', ['source_type' => 'ad', 'source_id' => '123', 'source_url' => 'https://fb.me/x'])->assertSuccessful();

        $row = WhatsappInboundMessage::withoutGlobalScopes()->first();
        $this->assertSame('verified', $row->attribution_status);
        $this->assertSame('provider_referral', $row->attribution_basis);

        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '900900', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $this->phoneNumberId],
            'statuses' => [['id' => 'wamid.out.1', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '966551110003']],
        ]]]]]]);
        $this->call('POST', '/api/v1/integrations/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, $this->appSecret),
        ], $raw)->assertSuccessful();

        $this->assertSame(1, WhatsappInboundMessage::withoutGlobalScopes()->count());
    }

    public function test_a_second_workspace_sees_none_of_it(): void
    {
        $link = $this->waLink();
        $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/whatsapp/simulate', ['link_id' => $link['id'], 'with_reference' => 2])->assertCreated();

        $other = $this->provisionTenant('Other Co');
        $this->actingAs($other['admin'])->getJson('/api/v1/tracking/whatsapp/metrics')->assertOk()->assertJsonPath('data.availability', 'unavailable')->assertJsonPath('data.metrics.inbound_messages', null);
        $this->actingAs($other['admin'])->getJson('/api/v1/tracking/whatsapp/inbound')->assertOk()->assertJsonCount(0, 'data.messages');
        $this->actingAs($other['admin'])->getJson('/api/v1/tracking/whatsapp/metrics?link_id='.$link['id'])->assertNotFound();
        $this->actingAs($other['admin'])->postJson('/api/v1/tracking/whatsapp/simulate', ['link_id' => $link['id'], 'with_reference' => 1])->assertNotFound();
    }

    public function test_a_sales_rep_cannot_simulate(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson('/api/v1/tracking/whatsapp/simulate', ['with_reference' => 1])->assertForbidden();
        $this->actingAs($rep)->deleteJson('/api/v1/tracking/whatsapp/simulate')->assertForbidden();
    }
}
