<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** An approved ad account is enough to bring its leads in: the token is borrowed, never copied, and only your own. */
class LeadsFromAnApprovedAccountTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Approved Co');
        config(['integrations.snapchat.client_id' => 'app', 'integrations.snapchat.client_secret' => 'shh']);
    }

    private function approve(): void
    {
        $this->asTenant($this->t['tenant'], fn () => AdConnection::create([
            'platform' => 'snapchat', 'credentials' => ['access_token' => 'old', 'refresh_token' => 'refresh'],
            'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true,
        ]));
    }

    public function test_a_lead_arrives_with_a_fresh_borrowed_token(): void
    {
        $this->approve();
        Http::fake([
            'accounts.snapchat.com/*' => Http::response(['access_token' => 'fresh']),
            'adsapi.snapchat.com/*' => Http::response(['leads' => [['id' => 'L1', 'first_name' => 'سالم', 'phone_number' => '+966500000031']]]),
        ]);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/ad-connections/snapchat/leads', ['account_id' => 'acc-1'])->assertOk();

        $integration = Integration::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('provider', 'snapchat')->sole();
        $this->assertArrayNotHasKey('access_token', $integration->credentials);

        $result = $this->asTenant($this->t['tenant'], fn () => app(LeadPuller::class)->pull($this->t['tenant'], $integration));

        $this->assertNull($result['error']);
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'adsapi.snapchat.com/v1/adaccounts/acc-1') && $r->header('Authorization')[0] === 'Bearer fresh');
    }

    public function test_it_needs_an_approval_of_your_own_company(): void
    {
        $this->approve();
        Http::fake();
        $other = $this->provisionTenant('Other Approved');

        $this->actingAs($other['admin'])->postJson('/api/v1/ad-connections/snapchat/leads', ['account_id' => 'acc-1'])->assertStatus(422);
        $this->actingAs($this->makeUser($this->t['tenant']))->postJson('/api/v1/ad-connections/snapchat/leads', ['account_id' => 'acc-1'])->assertForbidden();
        Http::assertNothingSent();
    }
}
