<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The optional signature and idempotency key on the shared webhook: absent means the shared secret alone as before, present and wrong
 * means refused, a replay inside the window is not ingested twice, and one workspace's key never opens another's endpoint.
 */
class WebhookSigningTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private string $secret = 'signing-test-secret-0123456789abcdef';

    private string $signingA = 'signing-key-a-0123456789abcdef0123456789';

    private string $signingB = 'signing-key-b-0123456789abcdef0123456789';

    private string $keyA;

    private string $keyB;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('');
        Cache::flush();
        $this->a = $this->provisionTenant('Signing Alpha');
        $this->b = $this->provisionTenant('Signing Beta');

        foreach (['a' => $this->signingA, 'b' => $this->signingB] as $side => $signing) {
            $endpoint = $this->asTenant($this->{$side}['tenant'], fn () => WebhookEndpoint::first());
            $endpoint->forceFill(['secret_hash' => Hash::make($this->secret), 'signing_key' => $signing])->saveQuietly();
            $this->{'key'.strtoupper($side)} = $endpoint->key;
        }
    }

    private function sign(array $payload, string $signingKey, ?int $at = null): array
    {
        $body = json_encode($payload);
        $at ??= time();

        return [$body, ['X-Webhook-Secret' => $this->secret, 'X-Mohtam-Timestamp' => (string) $at, 'X-Mohtam-Signature' => 'sha256='.hash_hmac('sha256', $at.'.'.$body, $signingKey), 'Content-Type' => 'application/json']];
    }

    private function deliver(string $key, string $body, array $headers)
    {
        return $this->call('POST', "/api/v1/integrations/webhooks/{$key}/leads", [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function people(array $t): int
    {
        return $this->asTenant($t['tenant'], fn () => Lead::query()->count());
    }

    private const LEAD = ['name' => 'Sig Person', 'mobile' => '0512345678'];

    public function test_a_sender_without_the_new_headers_works_exactly_as_before(): void
    {
        $this->withHeader('X-Webhook-Secret', $this->secret)->postJson("/api/v1/integrations/webhooks/{$this->keyA}/leads", self::LEAD)->assertOk();
        $this->assertSame(1, $this->people($this->a));
    }

    public function test_a_right_signature_is_accepted(): void
    {
        [$body, $headers] = $this->sign(self::LEAD, $this->signingA);
        $this->deliver($this->keyA, $body, $headers)->assertOk();
        $this->assertSame(1, $this->people($this->a));
    }

    public function test_a_forged_tampered_or_half_present_signature_is_refused(): void
    {
        [$body, $headers] = $this->sign(self::LEAD, 'not-the-key');
        $this->deliver($this->keyA, $body, $headers)->assertStatus(401);

        [$body, $headers] = $this->sign(self::LEAD, $this->signingA);
        $this->deliver($this->keyA, $body.' ', $headers)->assertStatus(401);

        [$body, $headers] = $this->sign(self::LEAD, $this->signingA);
        unset($headers['X-Mohtam-Signature']);
        $this->deliver($this->keyA, $body, $headers)->assertStatus(401);

        $this->assertSame(0, $this->people($this->a));
    }

    public function test_an_expired_timestamp_is_refused_even_with_the_right_key(): void
    {
        [$body, $headers] = $this->sign(self::LEAD, $this->signingA, time() - WebhookEndpoint::SIGNATURE_WINDOW - 30);
        $this->deliver($this->keyA, $body, $headers)->assertStatus(401);
        $this->assertSame(0, $this->people($this->a));
    }

    public function test_the_same_signed_delivery_twice_is_ingested_once(): void
    {
        [$body, $headers] = $this->sign(self::LEAD, $this->signingA);
        $this->deliver($this->keyA, $body, $headers)->assertOk();
        $again = $this->deliver($this->keyA, $body, $headers)->assertOk();
        $this->assertSame('replay_ignored', $again->json('data.outcome'));
        $this->assertSame(1, $this->people($this->a));
    }

    public function test_an_idempotency_key_makes_a_retry_the_same_registration(): void
    {
        $send = fn () => $this->withHeaders(['X-Webhook-Secret' => $this->secret, 'Idempotency-Key' => 'order-77'])->postJson("/api/v1/integrations/webhooks/{$this->keyA}/leads", self::LEAD)->assertOk();
        $send();
        $send();
        $this->assertSame(1, $this->people($this->a));
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => LeadSourceEvent::query()->where('provider_lead_id', 'idem:order-77')->where('was_duplicate', false)->count()));
    }

    public function test_one_workspaces_signing_key_never_opens_another_workspaces_endpoint(): void
    {
        [$body, $headers] = $this->sign(self::LEAD, $this->signingA);
        $this->deliver($this->keyB, $body, $headers)->assertStatus(401);
        $this->assertSame(0, $this->people($this->b));
        $this->assertSame(0, $this->people($this->a));
    }

    public function test_an_endpoint_with_no_key_issued_refuses_a_signed_delivery(): void
    {
        $this->asTenant($this->a['tenant'], fn () => WebhookEndpoint::first()->forceFill(['signing_key' => null])->saveQuietly());
        [$body, $headers] = $this->sign(self::LEAD, $this->signingA);
        $this->deliver($this->keyA, $body, $headers)->assertStatus(401);
    }

    public function test_the_signing_key_is_shown_once_stored_encrypted_and_never_serialised(): void
    {
        $integration = $this->asTenant($this->a['tenant'], fn () => Integration::query()->where('provider', 'generic_webhook')->first());
        $made = $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$integration->uuid}/webhooks", [])->assertCreated();
        $shown = $made->json('data.signing_key');
        $this->assertNotEmpty($shown);

        $row = DB::table('webhook_endpoints')->where('uuid', $made->json('data.endpoint.id'))->first();
        $this->assertNotSame($shown, $row->signing_key, 'stored encrypted');
        $this->assertStringNotContainsString($shown, json_encode($this->actingAs($this->a['admin'])->getJson('/api/v1/integrations')->json()));
    }
}
