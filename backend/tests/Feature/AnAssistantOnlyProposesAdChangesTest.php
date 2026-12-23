<?php

namespace Tests\Feature;

use App\Models\ActionProposal;
use App\Models\AdAccount;
use App\Models\Campaign;
use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** An AI client may ask for a campaign change; a person approves it, even where the workspace lets people self-approve. */
class AnAssistantOnlyProposesAdChangesTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Assist Ads');
        $this->campaign = $this->asTenant($this->t['tenant'], function () {
            Integration::create(['provider' => 'meta', 'name' => 'Meta', 'status' => 'connected', 'credentials' => ['access_token' => 'tok'], 'is_active' => true]);
            $account = AdAccount::create(['platform' => 'meta', 'external_id' => '999', 'currency' => 'SAR']);

            return Campaign::create(['platform' => 'meta', 'external_id' => 'c1', 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000, 'ad_account_id' => $account->id]);
        });
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
    }

    private function rpcCall(string $key, array $arguments)
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$key)->postJson('/api/v1/public/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'propose_ad_change', 'arguments' => $arguments],
        ]);
    }

    private function key(array $scopes): string
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => $scopes])->assertCreated()->json('data.plain');
    }

    public function test_it_waits_for_a_person_and_nothing_reaches_the_platform(): void
    {
        // The workspace lets people pause in one click; an assistant still waits.
        $this->actingAs($this->t['admin'])->patchJson('/api/v1/settings/self-approval', ['enabled' => true, 'actions' => ['pause']])->assertOk();

        $text = $this->rpcCall($this->key(['app:write']), ['campaign_id' => $this->campaign->uuid, 'action' => 'pause', 'reason' => 'التكلفة مرتفعة'])
            ->assertOk()->json('result.content.0.text');

        $this->assertStringContainsString('"waiting_for_approval":true', $text);
        $proposal = ActionProposal::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->sole();
        $this->assertSame('pending', $proposal->status);
        $this->assertSame('agent', $proposal->proposed_by);
        Http::assertNothingSent();
    }

    public function test_it_needs_the_write_scope_and_the_companys_own_campaign(): void
    {
        $this->rpcCall($this->key(['app:read']), ['campaign_id' => $this->campaign->uuid, 'action' => 'pause', 'reason' => 'x'])->assertJsonPath('error.code', -32602);

        $other = $this->provisionTenant('Other Ads');
        $this->actingAs($other['admin']);
        $foreign = $this->actingAs($other['admin'])->postJson('/api/v1/api-keys', ['name' => 'AI', 'scopes' => ['app:write']])->json('data.plain');
        $this->rpcCall($foreign, ['campaign_id' => $this->campaign->uuid, 'action' => 'pause', 'reason' => 'x'])->assertJsonPath('result.isError', true);
        $this->assertSame(0, ActionProposal::withoutGlobalScopes()->count());
    }
}
