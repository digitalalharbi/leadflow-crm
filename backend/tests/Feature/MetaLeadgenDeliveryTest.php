<?php

namespace Tests\Feature;

use App\Domain\Integrations\MetaOAuth;
use App\Jobs\ProcessMetaLeadgen;
use App\Models\Integration;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A lead filled in on Meta reaches the workspace that owns the Page — and no other.
 *
 * Meta sends every Page's leads to one callback and says only "lead 123 on Page 456".
 * The Page id is the sole thing that decides whose lead it is, so these tests are about
 * a forged delivery changing nothing and one workspace never receiving another's lead.
 */
class MetaLeadgenDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'meta-app-secret-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        // Listeners of a new lead are not what these tests are about; keep them off the sync queue.
        Queue::fake();

        config([
            'integrations.meta.app_id' => '123456789',
            'integrations.meta.app_secret' => self::SECRET,
            'integrations.meta.verify_token' => 'verify-me',
        ]);
    }

    private function body(string $page = '111', string $lead = '999'): string
    {
        return json_encode(['object' => 'page', 'entry' => [[
            'id' => $page,
            'changes' => [['field' => 'leadgen', 'value' => ['page_id' => $page, 'leadgen_id' => $lead, 'form_id' => '777']]],
        ]]]);
    }

    private function deliver(string $raw, ?string $signature = null)
    {
        $signature ??= 'sha256='.hash_hmac('sha256', $raw, self::SECRET);

        return $this->call('POST', '/api/v1/integrations/meta/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $raw);
    }

    private function connect(array $bundle, string $page, string $token = 'page-token'): Integration
    {
        return $this->asTenant($bundle['tenant'], fn () => Integration::create([
            'provider' => 'meta',
            'name' => 'Meta',
            'status' => Integration::CONNECTED,
            'is_active' => true,
            'credentials' => ['access_token' => 'user-token', 'page_tokens' => [$page => $token]],
            'config' => ['page_ids' => [$page]],
        ]));
    }

    /** Runs the job the way a worker would, without the fake queue standing in the way. */
    private function process(string $page, string $lead, ?string $form = null): void
    {
        app()->call([new ProcessMetaLeadgen($page, $lead, $form), 'handle']);
    }

    private function fakeLead(string $leadId = '999'): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response([
            'id' => $leadId,
            'created_time' => '2026-12-07T10:00:00+0000',
            'campaign_name' => 'Spring launch',
            'field_data' => [
                ['name' => 'full_name', 'values' => ['Nora Test']],
                ['name' => 'phone_number', 'values' => ['0512345678']],
            ],
        ])]);
    }

    public function test_the_subscription_handshake_answers_only_the_right_token(): void
    {
        $this->get('/api/v1/integrations/meta/webhook?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=4242')
            ->assertOk()->assertSee('4242');

        $this->get('/api/v1/integrations/meta/webhook?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=4242')
            ->assertForbidden();
    }

    public function test_a_delivery_with_a_bad_or_missing_signature_queues_nothing(): void
    {
        Queue::fake();

        $this->deliver($this->body(), 'sha256=deadbeef')->assertForbidden();
        $this->deliver($this->body(), '')->assertForbidden();
        $this->deliver($this->body(), 'sha256='.hash_hmac('sha256', $this->body(), 'another-secret'))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_a_signed_delivery_queues_one_job_per_lead(): void
    {
        Queue::fake();

        $this->deliver($this->body('111', '999'))->assertOk();

        Queue::assertPushed(ProcessMetaLeadgen::class, 1);
    }

    public function test_the_signature_is_checked_against_the_raw_body(): void
    {
        $this->assertTrue(app(MetaOAuth::class)->verifyDelivery('{"a":1}', 'sha256='.hash_hmac('sha256', '{"a":1}', self::SECRET)));
        $this->assertFalse(app(MetaOAuth::class)->verifyDelivery('{"a": 1}', 'sha256='.hash_hmac('sha256', '{"a":1}', self::SECRET)));

        config(['integrations.meta.app_secret' => null]);
        $this->assertFalse(app(MetaOAuth::class)->verifyDelivery('x', 'sha256='.hash_hmac('sha256', 'x', '')));
    }

    public function test_a_lead_lands_in_the_workspace_that_owns_the_page(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $this->connect($a, '111');
        $this->fakeLead();

        $this->process('111', '999', '777');

        $this->asTenant($a['tenant'], function () {
            $lead = Lead::first();
            $this->assertNotNull($lead);
            $this->assertSame('Nora Test', $lead->full_name);
        });
    }

    public function test_a_lead_for_another_workspaces_page_never_reaches_this_one(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $b = $this->provisionTenant('Beta Co');
        $this->connect($a, '111');
        $this->connect($b, '222');
        $this->fakeLead();

        $this->process('111', '999', '777');

        $this->assertSame(1, $this->asTenant($a['tenant'], fn () => Lead::count()));
        $this->assertSame(0, $this->asTenant($b['tenant'], fn () => Lead::count()));
    }

    public function test_a_page_nobody_has_connected_is_dropped_without_calling_meta(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $this->connect($a, '111');
        Http::fake();

        $this->process('555', '999');

        Http::assertNothingSent();
        $this->assertSame(0, $this->asTenant($a['tenant'], fn () => Lead::count()));
    }

    public function test_a_page_claimed_by_two_workspaces_belongs_to_neither(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $b = $this->provisionTenant('Beta Co');
        $this->connect($a, '111');
        $this->connect($b, '111');
        Http::fake();

        $this->process('111', '999');

        Http::assertNothingSent();
        $this->assertSame(0, $this->asTenant($a['tenant'], fn () => Lead::count()));
        $this->assertSame(0, $this->asTenant($b['tenant'], fn () => Lead::count()));
    }

    public function test_connecting_a_page_already_held_by_another_workspace_does_not_claim_it(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $b = $this->provisionTenant('Beta Co');
        $this->connect($a, '111');

        Http::fake(['graph.facebook.com/*/subscribed_apps*' => Http::response(['success' => true])]);

        $stored = $this->asTenant($b['tenant'], fn () => app(MetaOAuth::class)->store([
            'access_token' => 'long', 'expires_at' => null, 'user_id' => '1', 'user_name' => 'B',
            'granted' => MetaOAuth::SCOPES,
            'pages' => [
                ['id' => '111', 'name' => 'Taken', 'access_token' => 'x'],
                ['id' => '333', 'name' => 'Free', 'access_token' => 'y'],
            ],
        ]));

        $this->assertSame(['333'], $stored->config['page_ids']);
        $this->assertSame(['111'], $stored->config['unclaimed_page_ids']);
        $this->assertArrayNotHasKey('111', $stored->credentials['page_tokens']);
    }

    public function test_a_redelivered_notification_is_not_a_second_lead(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $this->connect($a, '111');
        $this->fakeLead();

        $this->process('111', '999');
        $this->process('111', '999');

        $this->assertSame(1, $this->asTenant($a['tenant'], fn () => Lead::count()));
    }

    public function test_a_dead_token_marks_the_connection_instead_of_retrying_forever(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $integration = $this->connect($a, '111');
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'expired']], 400)]);

        $this->process('111', '999');

        $this->asTenant($a['tenant'], function () use ($integration) {
            $this->assertSame(Integration::ERROR, $integration->fresh()->status);
            $this->assertSame(0, Lead::count());
        });
    }
}
