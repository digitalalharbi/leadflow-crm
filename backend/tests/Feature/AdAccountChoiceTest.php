<?php

namespace Tests\Feature;

use App\Models\AdConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** An admin sees the accounts a connection reaches, chooses which are synced, and nobody else's. */
class AdAccountChoiceTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Choice Co');
    }

    private function connect(): AdConnection
    {
        return $this->asTenant($this->t['tenant'], fn () => AdConnection::create([
            'platform' => 'meta', 'credentials' => ['access_token' => 'tok'], 'config' => ['account_ids' => ['2']], 'mode' => 'live', 'is_active' => true,
        ]));
    }

    private function fakeMeta(): void
    {
        Http::fake([
            'graph.facebook.com/*me/adaccounts*' => Http::response(['data' => [
                ['account_id' => '1', 'id' => 'act_1', 'name' => 'الأول', 'currency' => 'SAR', 'account_status' => 1],
                ['account_id' => '2', 'id' => 'act_2', 'name' => 'الثاني', 'currency' => 'SAR', 'account_status' => 1],
            ]]),
            'graph.facebook.com/*' => Http::response(['data' => []]),
        ]);
    }

    public function test_the_list_holds_every_account_and_the_choice_is_saved(): void
    {
        $this->connect();
        $this->fakeMeta();

        $accounts = $this->actingAs($this->t['admin'])->getJson('/api/v1/ad-connections/meta/accounts')->assertOk()->json('data.accounts');
        $this->assertCount(2, $accounts);
        $this->assertSame(['1' => false, '2' => true], collect($accounts)->pluck('selected', 'id')->all());

        $this->actingAs($this->t['admin'])->putJson('/api/v1/ad-connections/meta/accounts', ['ids' => ['1']])->assertOk();
        $this->assertSame(['1'], AdConnection::withoutGlobalScopes()->sole()->config['account_ids']);
    }

    public function test_an_update_now_reads_only_the_chosen_accounts(): void
    {
        $this->connect();
        $this->fakeMeta();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/ad-connections/meta/sync')->assertOk()->assertJsonPath('data.accounts', 1);
    }

    public function test_a_rep_and_another_company_get_nothing(): void
    {
        $this->connect();
        Http::fake();

        $this->actingAs($this->makeUser($this->t['tenant']))->getJson('/api/v1/ad-connections/meta/accounts')->assertForbidden();
        $this->actingAs($this->provisionTenant('Other Choice')['admin'])->getJson('/api/v1/ad-connections/meta/accounts')->assertStatus(422);
        Http::assertNothingSent();
    }
}
