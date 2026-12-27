<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Jobs\ProcessLinkedInLead;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** A genuine signature over one body is worthless for another: the body that arrives is the body that was signed. */
class SignedDeliveryTamperTest extends TestCase
{
    use RefreshDatabase;

    private const LI_SECRET = 'li-client-secret-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
    }

    public function test_linkedin_refuses_a_body_that_is_not_the_one_signed_and_queues_nothing(): void
    {
        Queue::fake();
        config(['integrations.linkedin.client_secret' => self::LI_SECRET, 'integrations.linkedin.client_id' => 'cid', 'integrations.linkedin.lead_sync' => true]);
        $a = $this->provisionTenant('Tam A');
        $b = $this->provisionTenant('Tam B');
        foreach ([[$a, '111'], [$b, '222']] as [$t, $account]) {
            $this->asTenant($t['tenant'], function () use ($account) {
                AdConnection::create(['platform' => 'linkedin', 'credentials' => ['access_token' => 'tok'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]);
                Integration::create(['provider' => 'linkedin', 'name' => 'LinkedIn', 'status' => Integration::CONNECTED, 'is_active' => true, 'credentials' => ['account_id' => $account], 'config' => ['via' => 'ads']]);
            });
        }
        $body = fn (string $account) => json_encode([
            'type' => 'LEAD_ACTION', 'leadGenFormResponse' => 'urn:li:leadGenFormResponse:resp-1', 'leadGenForm' => 'urn:li:versionedLeadGenForm:(urn:li:leadGenForm:1,1)',
            'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:'.$account], 'leadType' => 'SPONSORED', 'leadAction' => 'CREATED', 'occurredAt' => 1767225600000,
        ]);
        $signedForA = hash_hmac('sha256', 'hmacsha256='.$body('111'), self::LI_SECRET);

        // The signature is genuine for workspace A's account; the body now names B's.
        $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => $signedForA], $body('222'))->assertForbidden();
        Queue::assertNothingPushed();

        $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => $signedForA], $body('111'))->assertOk();
        Queue::assertPushed(ProcessLinkedInLead::class, 1);
    }

    public function test_whatsapp_refuses_a_body_that_is_not_the_one_signed_and_files_nothing(): void
    {
        $a = $this->provisionTenant('Wa Tam A');
        $secret = 'alpha-app-secret-0123456789';
        $this->asTenant($a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp Business', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => ['phone_number_id' => '1000000001'], 'credentials' => ['verify_token' => 'v', 'app_secret' => $secret], 'is_active' => true,
        ]));
        $payload = fn (string $text) => json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1000000001'],
            'messages' => [['from' => '966551110001', 'id' => 'wamid.'.md5($text), 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]], JSON_UNESCAPED_UNICODE);
        $signature = 'sha256='.hash_hmac('sha256', $payload('الأصل'), $secret);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature];

        $this->call('POST', '/api/v1/integrations/whatsapp/webhook', [], [], [], $server, $payload('معدَّل'))->assertStatus(401);

        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->count());
        $this->assertDatabaseHas('whatsapp_events', ['outcome' => 'invalid_signature']);
        $this->assertStringNotContainsString('معدَّل', json_encode(\DB::table('whatsapp_events')->get()));
    }
}
