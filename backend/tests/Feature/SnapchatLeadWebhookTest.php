<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Snapchat pushes lead forms by signed webhook: registered through the approval, verified by HMAC, one workspace each. */
class SnapchatLeadWebhookTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Listeners are not what is proven here (and a queued listener cannot serialise the event on PHP 8.3).
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        // Whichever way the access token is renewed, it comes back as `tok`.
        Http::fake(['accounts.snapchat.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600])]);
        $this->a = $this->provisionTenant('Snap Alpha');
        $this->b = $this->provisionTenant('Snap Beta');
    }

    /** @return array{0:string,1:Integration} the webhook url key and the integration */
    private function setUpWorkspace(array $t, string $account = 'acc-1'): array
    {
        $this->asTenant($t['tenant'], fn () => AdConnection::create([
            'platform' => 'snapchat', 'credentials' => ['access_token' => 'tok', 'refresh_token' => 'r'],
            'config' => ['via' => 'oauth', 'access_expires_at' => now()->addMinutes(40)->toIso8601String()], 'mode' => 'live', 'is_active' => true,
        ]));
        $url = $this->actingAs($t['admin'])->postJson('/api/v1/ad-connections/snapchat/leads', ['account_id' => $account])->assertOk()->json('data.webhook_url');
        app('auth')->forgetGuards();

        return [basename($url), Integration::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('provider', 'snapchat')->sole()];
    }

    private function sign(string $body, string $secret, string $t = '1767225600'): array
    {
        return ['Signature' => hash_hmac('sha256', $t.'.'.$body, $secret), 't' => $t, 'Content-Type' => 'application/json'];
    }

    private function lead(string $id, string $phone): array
    {
        return ['lead_id' => $id, 'form_id' => 'F1', 'ad_account_id' => 'acc-1', 'campaign_id' => 'C1', 'campaign_name' => 'Ramadan', 'ad_squad_id' => 'S1', 'ad_squad_name' => 'Riyadh', 'ad_id' => 'A1', 'ad_name' => 'Video', 'create_time' => (string) (now()->timestamp * 1000), 'full_name' => 'Salem', 'phone_number' => $phone];
    }

    public function test_registering_a_form_stores_its_secret_and_a_signed_delivery_becomes_one_lead_in_any_phone_format(): void
    {
        [$key, $integration] = $this->setUpWorkspace($this->a);
        Http::fake(['adsapi.snapchat.com/v1/lead_gen/integrations/public_webhook' => Http::response(['integration' => ['hmacSecret' => 'shh-secret']])]);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/snapchat/lead-webhook', ['form_id' => 'F1'])->assertOk()->assertJsonPath('data.forms', 1);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer tok') && $r['form_id'] === 'F1' && str_contains($r['webhook_url'], '/api/v1/integrations/snapchat/webhook/'.$key));
        $this->assertNotContains('shh-secret', array_values($integration->fresh()->makeVisible('credentials')->toArray()['credentials'] ?? []));

        app('auth')->forgetGuards();
        $one = json_encode($this->lead('L1', '0512345678'));
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $this->server($this->sign($one, 'shh-secret')), $one)->assertOk()->assertJsonPath('data.created', 1);

        // Another lead id, same person written another way: one lead; the same lead id again: taken once.
        $two = json_encode($this->lead('L2', '+966 51 234 5678'));
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $this->server($this->sign($two, 'shh-secret')), $two)->assertOk();
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $this->server($this->sign($two, 'shh-secret')), $two)->assertOk()->assertJsonPath('data.skipped', 1);

        $leads = Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->get();
        $this->assertCount(1, $leads);
        $this->assertSame('Ramadan', $leads->first()->campaign_name);
    }

    public function test_an_unsigned_wrongly_signed_or_unknown_delivery_is_refused_and_creates_nothing(): void
    {
        [$key, $integration] = $this->setUpWorkspace($this->a);
        $integration->forceFill(['credentials' => $integration->credentials + ['hmac_secrets' => ['good']]])->save();
        $body = json_encode($this->lead('L9', '0500000009'));

        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $this->server(['Content-Type' => 'application/json']), $body)->assertStatus(401);
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $this->server($this->sign($body, 'wrong')), $body)->assertStatus(401);
        $this->call('POST', '/api/v1/integrations/snapchat/webhook/nosuchkey', [], [], [], $this->server($this->sign($body, 'good')), $body)->assertStatus(401);
        // A body altered after signing.
        $signed = $this->sign($body, 'good');
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $this->server($signed), str_replace('Salem', 'Mallory', $body))->assertStatus(401);

        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_one_workspaces_secret_never_opens_another_workspaces_endpoint(): void
    {
        [$keyA, $a] = $this->setUpWorkspace($this->a);
        [$keyB, $b] = $this->setUpWorkspace($this->b);
        $a->forceFill(['credentials' => $a->credentials + ['hmac_secrets' => ['secret-a']]])->save();
        $b->forceFill(['credentials' => $b->credentials + ['hmac_secrets' => ['secret-b']]])->save();
        $body = json_encode($this->lead('X1', '0555555555'));

        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$keyB}", [], [], [], $this->server($this->sign($body, 'secret-a')), $body)->assertStatus(401);
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$keyA}", [], [], [], $this->server($this->sign($body, 'secret-a')), $body)->assertOk();

        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
    }

    public function test_registering_needs_your_own_approval_and_an_admin(): void
    {
        Http::fake();

        $this->actingAs($this->b['admin'])->postJson('/api/v1/ad-connections/snapchat/lead-webhook', ['form_id' => 'F1'])->assertStatus(422);
        $this->actingAs($this->makeUser($this->a['tenant']))->postJson('/api/v1/ad-connections/snapchat/lead-webhook', ['form_id' => 'F1'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_refusal_by_snapchat_keeps_no_secret(): void
    {
        $this->setUpWorkspace($this->a);
        Http::fake(['adsapi.snapchat.com/*' => Http::response(['request_status' => 'ERROR'], 403)]);

        $this->actingAs($this->a['admin'])->postJson('/api/v1/ad-connections/snapchat/lead-webhook', ['form_id' => 'F1'])->assertStatus(422);
        $this->assertArrayNotHasKey('hmac_secrets', Integration::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('provider', 'snapchat')->sole()->credentials);
    }

    private function server(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $server + ['CONTENT_TYPE' => 'application/json'];
    }
}
