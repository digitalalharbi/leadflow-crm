<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use App\Models\Integration;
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

    }

    private function approve(): void
    {
        $this->asTenant($this->t['tenant'], fn () => AdConnection::create([
            'platform' => 'tiktok', 'credentials' => ['access_token' => 'borrowed'],
            'config' => ['via' => 'oauth'], 'mode' => 'live', 'is_active' => true,
        ]));
    }

    public function test_a_lead_arrives_with_the_borrowed_token(): void
    {
        $this->approve();
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [['lead_id' => 'L1', 'name' => 'سالم', 'phone_number' => '+966500000031']]]])]);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/ad-connections/tiktok/leads', ['account_id' => 'acc-1', 'page_id' => '123'])->assertOk();

        $integration = Integration::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('provider', 'tiktok')->sole();
        $this->assertArrayNotHasKey('access_token', $integration->credentials);

        $result = $this->asTenant($this->t['tenant'], fn () => app(LeadPuller::class)->pull($this->t['tenant'], $integration));

        $this->assertNull($result['error']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'business-api.tiktok.com') && $r->header('Access-Token')[0] === 'borrowed');
    }

    public function test_it_needs_an_approval_of_your_own_company(): void
    {
        $this->approve();
        Http::fake();
        $other = $this->provisionTenant('Other Approved');

        $this->actingAs($other['admin'])->postJson('/api/v1/ad-connections/tiktok/leads', ['account_id' => 'acc-1', 'page_id' => '123'])->assertStatus(422);
        $this->actingAs($this->makeUser($this->t['tenant']))->postJson('/api/v1/ad-connections/tiktok/leads', ['account_id' => 'acc-1', 'page_id' => '123'])->assertForbidden();
        Http::assertNothingSent();
    }
}
