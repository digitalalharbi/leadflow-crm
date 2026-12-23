<?php

namespace Tests\Feature;

use App\Jobs\ProcessLinkedInLead;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\Lead;
use App\Services\Integrations\ApprovedCredentials;
use App\Services\Integrations\Providers\LinkedInLeadProvider;
use App\Services\Leads\LeadIngestionService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * LinkedIn tells one callback "response R on account A"; the account decides whose lead it is, the signature decides
 * whether to believe it. Fakes only: no LinkedIn call leaves these tests.
 */
class LinkedInLeadNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'li-client-secret-for-tests';

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        config(['integrations.linkedin.client_secret' => self::SECRET, 'integrations.linkedin.client_id' => 'cid', 'integrations.linkedin.lead_sync' => true, 'integrations.app_url' => 'https://mohtam.test']);
        $this->a = $this->provisionTenant('Li Alpha');
        $this->b = $this->provisionTenant('Li Beta');
    }

    private function connect(array $t, string $account): Integration
    {
        return $this->asTenant($t['tenant'], function () use ($account) {
            AdConnection::create(['platform' => 'linkedin', 'credentials' => ['access_token' => 'tok'], 'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true]);

            return Integration::create([
                'provider' => 'linkedin', 'name' => 'LinkedIn', 'status' => Integration::CONNECTED, 'is_active' => true,
                'credentials' => ['account_id' => $account], 'config' => ['via' => 'ads'],
            ]);
        });
    }

    private function notification(string $account = '111', string $response = 'resp-1-5', string $action = 'CREATED'): string
    {
        return json_encode([
            'type' => 'LEAD_ACTION', 'leadGenFormResponse' => 'urn:li:leadGenFormResponse:'.$response, 'leadGenForm' => 'urn:li:versionedLeadGenForm:(urn:li:leadGenForm:1,1)',
            'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:'.$account], 'leadType' => 'SPONSORED', 'leadAction' => $action, 'occurredAt' => 1767225600000,
        ]);
    }

    private function deliver(string $raw, ?string $sig = null)
    {
        $sig ??= hash_hmac('sha256', 'hmacsha256='.$raw, self::SECRET);

        return $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => $sig], $raw);
    }

    private function response(string $phone): array
    {
        return ['id' => 'resp-1-5', 'submittedAt' => now()->getTimestampMs(), 'formResponse' => ['answers' => [['questionId' => 1, 'answerDetails' => ['textQuestionAnswer' => ['answer' => '+966 51 234 5678']]]]]];
    }

    public function test_the_address_check_answers_with_the_clients_hmac_and_refuses_without_a_secret(): void
    {
        $this->getJson('/api/v1/integrations/linkedin/webhook?challengeCode=abc-123')->assertOk()
            ->assertJsonPath('challengeCode', 'abc-123')
            ->assertJsonPath('challengeResponse', hash_hmac('sha256', 'abc-123', self::SECRET));

        config(['integrations.linkedin.client_secret' => null]);
        $this->getJson('/api/v1/integrations/linkedin/webhook?challengeCode=abc-123')->assertForbidden();
    }

    public function test_a_forged_or_unsigned_delivery_changes_nothing(): void
    {
        Queue::fake();
        $raw = $this->notification();

        $this->deliver($raw, 'deadbeef')->assertForbidden();
        $this->deliver($raw, hash_hmac('sha256', $raw, self::SECRET))->assertForbidden(); // signed without the "hmacsha256=" prefix
        $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_a_signed_creation_is_queued_and_a_deletion_or_unroutable_owner_is_not(): void
    {
        Queue::fake();

        $this->deliver($this->notification('111', 'r1'))->assertOk();
        $this->deliver($this->notification('111', 'r2', 'DELETED'))->assertOk();
        $this->deliver(str_replace('sponsoredAccount', 'organization', $this->notification('111', 'r3')))->assertOk();
        $this->deliver(str_replace('urn:li:leadGenFormResponse:r4', '../etc', $this->notification('111', 'r4')))->assertOk();

        Queue::assertPushed(ProcessLinkedInLead::class, 1);
    }

    public function test_the_response_is_read_with_the_owning_workspaces_token_and_becomes_one_lead_there_only(): void
    {
        $this->connect($this->a, '111');
        $this->connect($this->b, '222');
        Http::fake(['api.linkedin.com/rest/leadFormResponses/*' => Http::response($this->response('x')), 'api.linkedin.com/rest/leadForms/*' => Http::response([])]);

        (new ProcessLinkedInLead('111', 'resp-1-5'))->handle(app(ApprovedCredentials::class), app(LinkedInLeadProvider::class), app(LeadIngestionService::class), app(TenantContext::class));
        // The same notification again is taken once.
        (new ProcessLinkedInLead('111', 'resp-1-5'))->handle(app(ApprovedCredentials::class), app(LinkedInLeadProvider::class), app(LeadIngestionService::class), app(TenantContext::class));

        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer tok') && str_ends_with($r->url(), '/leadFormResponses/resp-1-5'));
    }

    public function test_an_account_claimed_by_two_workspaces_reaches_neither(): void
    {
        $this->connect($this->a, '333');
        $this->connect($this->b, '333');
        Http::fake();

        (new ProcessLinkedInLead('333', 'resp-1-5'))->handle(app(ApprovedCredentials::class), app(LinkedInLeadProvider::class), app(LeadIngestionService::class), app(TenantContext::class));

        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_subscribing_asks_linkedin_for_this_workspaces_own_account_and_needs_an_admin(): void
    {
        $this->connect($this->a, '111');
        Http::fake(['api.linkedin.com/rest/leadNotifications' => Http::response('', 201)]);

        $this->actingAs($this->makeUser($this->a['tenant']))->postJson('/api/v1/ad-connections/linkedin/lead-notifications')->assertForbidden();
        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/linkedin/lead-notifications')->assertOk();

        Http::assertSent(fn ($r) => $r->url() === 'https://api.linkedin.com/rest/leadNotifications'
            && $r['webhook'] === 'https://mohtam.test/api/v1/integrations/linkedin/webhook'
            && $r['owner']['sponsoredAccount'] === 'urn:li:sponsoredAccount:111' && $r['leadType'] === 'SPONSORED');
        $this->actingAs($this->a['admin'])->getJson('/api/v1/ad-connections/linkedin/lead-notifications')->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.subscribed_at', fn ($v) => $v !== null);
        // Another workspace has no subscription and no connection of its own.
        $this->actingAs($this->b['admin'])->getJson('/api/v1/ad-connections/linkedin/lead-notifications')->assertOk()->assertJsonPath('data.subscribed_at', null);
        $this->actingAs($this->b['admin'])->postJson('/api/v1/ad-connections/linkedin/lead-notifications')->assertStatus(422);
    }

    public function test_subscribing_is_refused_while_the_console_switch_or_the_app_is_off(): void
    {
        $this->connect($this->a, '111');
        Http::fake();
        config(['integrations.linkedin.lead_sync' => false]);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/linkedin/lead-notifications')->assertStatus(422);
        Http::assertNothingSent();
    }
}
