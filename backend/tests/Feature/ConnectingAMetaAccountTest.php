<?php

namespace Tests\Feature;

use App\Domain\Integrations\MetaOAuth;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\MetaDeletionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A workspace can connect its own Meta account, and Meta can tell us when a person lets go.
 *
 * The two callbacks are public URLs anyone can POST to, so the tests that matter most are the
 * ones that prove a forged request changes nothing — and that one workspace's person cannot
 * reach another workspace's connection.
 */
class ConnectingAMetaAccountTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'meta-app-secret-for-tests';

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();

        $this->t = $this->provisionTenant('Meta Co');

        config([
            'integrations.meta.app_id' => '123456789',
            'integrations.meta.app_secret' => self::SECRET,
            'integrations.app_url' => 'https://app.example.test',
        ]);
    }

    private function state(array $overrides = []): string
    {
        return Crypt::encryptString(json_encode(array_merge([
            'p' => 'meta',
            'tenant' => $this->t['tenant']->id,
            'user' => $this->t['admin']->id,
            'issued' => now()->timestamp,
            'nonce' => 'abc',
        ], $overrides)));
    }

    private function signed(array $data, ?string $secret = null): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode($data + ['algorithm' => 'HMAC-SHA256'])), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $secret ?? self::SECRET, true)), '+/', '-_'), '=');

        return $sig.'.'.$payload;
    }

    private function fakeGraph(array $granted = MetaOAuth::SCOPES, string $userId = '5551234'): void
    {
        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::sequence()
                ->push(['access_token' => 'short-token', 'expires_in' => 3600])
                ->push(['access_token' => 'long-token', 'expires_in' => 5183944]),
            'graph.facebook.com/*/me/permissions*' => Http::response(['data' => array_map(
                fn ($p) => ['permission' => $p, 'status' => 'granted'], $granted)]),
            'graph.facebook.com/*/me*' => Http::response(['id' => $userId, 'name' => 'Some Person']),
        ]);
    }

    private function connectedFor(array $tenantBundle, string $userId): Integration
    {
        return $this->asTenant($tenantBundle['tenant'], fn () => Integration::create([
            'provider' => 'meta',
            'name' => 'Meta',
            'status' => Integration::CONNECTED,
            'credentials' => ['access_token' => 'tok-'.$userId],
            'config' => ['meta_user_id' => $userId, 'meta_user_name' => 'Someone'],
        ]));
    }

    // ------------------------------------------------------------ starting

    public function test_an_admin_is_given_a_consent_url_asking_for_exactly_the_permissions_the_product_needs(): void
    {
        $url = $this->actingAs($this->t['admin'])
            ->postJson('/api/v1/integrations/meta/authorize')
            ->assertOk()
            ->json('data.url');

        $this->assertStringStartsWith('https://www.facebook.com/', $url);

        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('123456789', $query['client_id']);
        $this->assertSame(config('app.url').'/oauth/meta/callback', $query['redirect_uri']);
        $this->assertSame(MetaOAuth::SCOPES, explode(',', $query['scope']));
        $this->assertNotEmpty($query['state']);
    }

    public function test_a_rep_cannot_start_a_connection(): void
    {
        $rep = User::factory()->create(['tenant_id' => $this->t['tenant']->id, 'role' => Role::Sales]);

        $this->actingAs($rep)->postJson('/api/v1/integrations/meta/authorize')->assertForbidden();
    }

    public function test_the_platform_says_when_it_is_the_one_not_configured(): void
    {
        config(['integrations.meta.app_secret' => null]);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/integrations/meta/authorize')->assertStatus(503);
    }

    // ------------------------------------------------------------- coming back

    public function test_a_completed_consent_stores_a_long_lived_grant_against_the_workspace(): void
    {
        $this->fakeGraph();

        $this->get('/oauth/meta/callback?code=AQD&state='.urlencode($this->state()))
            ->assertRedirect('https://app.example.test/integrations?meta=connected');

        $connection = Integration::withoutGlobalScopes()
            ->where('tenant_id', $this->t['tenant']->id)->where('provider', 'meta')->first();

        $this->assertNotNull($connection);
        $this->assertSame(Integration::CONNECTED, $connection->status);
        // The long-lived token, never the hour-long one.
        $this->assertSame('long-token', $connection->credentials['access_token']);
        $this->assertSame('5551234', $connection->config['meta_user_id']);
        $this->assertEqualsCanonicalizing(MetaOAuth::SCOPES, $connection->config['granted_permissions']);
    }

    public function test_a_grant_missing_a_required_permission_is_refused_rather_than_stored(): void
    {
        $this->fakeGraph(array_diff(MetaOAuth::SCOPES, ['leads_retrieval']));

        $this->get('/oauth/meta/callback?code=AQD&state='.urlencode($this->state()))
            ->assertRedirect('https://app.example.test/integrations?meta=error&reason=missing_permissions');

        $this->assertSame(0, Integration::withoutGlobalScopes()->where('provider', 'meta')->count());
    }

    public function test_a_tampered_expired_or_foreign_state_writes_nothing(): void
    {
        Http::fake();

        foreach ([
            'not-a-real-state',
            $this->state(['issued' => now()->subHour()->timestamp]),
            // A state minted for Google is signed with the same key and must still not work here.
            $this->state(['p' => 'google']),
        ] as $state) {
            $this->get('/oauth/meta/callback?code=AQD&state='.urlencode($state))
                ->assertRedirect('https://app.example.test/integrations?meta=error&reason=invalid_state');
        }

        Http::assertNothingSent();
        $this->assertSame(0, Integration::withoutGlobalScopes()->where('provider', 'meta')->count());
    }

    public function test_pressing_cancel_on_metas_screen_says_so(): void
    {
        $this->get('/oauth/meta/callback?error=access_denied&error_reason=user_denied&state='.urlencode($this->state()))
            ->assertRedirect('https://app.example.test/integrations?meta=error&reason=declined');
    }

    public function test_reconnecting_replaces_the_grant_instead_of_adding_one(): void
    {
        $this->connectedFor($this->t, 'old-user');
        $this->fakeGraph();

        $this->get('/oauth/meta/callback?code=AQD&state='.urlencode($this->state()))->assertRedirect();

        $this->assertSame(1, Integration::withoutGlobalScopes()->where('provider', 'meta')->count());
    }

    public function test_disconnecting_forgets_the_grant(): void
    {
        $this->connectedFor($this->t, '5551234');
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);

        $this->actingAs($this->t['admin'])->postJson('/api/v1/integrations/meta/disconnect')->assertOk();

        $connection = Integration::withoutGlobalScopes()->where('provider', 'meta')->first();
        $this->assertSame(Integration::NOT_CONNECTED, $connection->status);
        $this->assertEmpty($connection->credentials);
        $this->assertArrayNotHasKey('meta_user_id', $connection->config);
    }

    // ------------------------------------------------------- Meta's own callbacks

    public function test_a_verified_deauthorize_disconnects_that_person_everywhere_and_only_them(): void
    {
        $mine = $this->connectedFor($this->t, '5551234');
        $other = $this->provisionTenant('Other Co');
        $theirs = $this->connectedFor($other, '999');

        $this->postJson('/api/v1/integrations/meta/deauthorize', ['signed_request' => $this->signed(['user_id' => '5551234'])])
            ->assertOk();

        $this->assertSame(Integration::NOT_CONNECTED, $mine->fresh()->status);
        $this->assertEmpty($mine->fresh()->credentials);

        // Another workspace's person is untouched, token and all.
        $this->assertSame(Integration::CONNECTED, $theirs->fresh()->status);
        $this->assertSame('tok-999', $theirs->fresh()->credentials['access_token']);
    }

    public function test_a_forged_or_unsigned_deauthorize_changes_nothing(): void
    {
        $mine = $this->connectedFor($this->t, '5551234');

        foreach ([
            $this->signed(['user_id' => '5551234'], 'someone-elses-secret'),
            'garbage',
            '',
            // Right signature, wrong algorithm claim.
            (function () {
                $payload = rtrim(strtr(base64_encode(json_encode(['user_id' => '5551234', 'algorithm' => 'none'])), '+/', '-_'), '=');

                return rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, self::SECRET, true)), '+/', '-_'), '=').'.'.$payload;
            })(),
        ] as $bad) {
            $this->postJson('/api/v1/integrations/meta/deauthorize', ['signed_request' => $bad])->assertStatus(400);
        }

        $this->assertSame(Integration::CONNECTED, $mine->fresh()->status);
    }

    public function test_a_verified_data_deletion_clears_what_we_hold_and_answers_with_a_status_page(): void
    {
        $mine = $this->connectedFor($this->t, '5551234');

        $response = $this->postJson('/api/v1/integrations/meta/data-deletion', ['signed_request' => $this->signed(['user_id' => '5551234'])])
            ->assertOk()
            ->assertJsonStructure(['url', 'confirmation_code']);

        $code = $response->json('confirmation_code');

        $this->assertEmpty($mine->fresh()->credentials);
        $this->assertArrayNotHasKey('meta_user_id', $mine->fresh()->config);

        $record = MetaDeletionRequest::where('code', $code)->first();
        $this->assertSame(1, $record->connections_cleared);
        // A hash, never the id itself.
        $this->assertSame(hash('sha256', '5551234'), $record->subject_hash);

        $this->get($response->json('url'))->assertOk()->assertSee($code);
    }

    public function test_a_forged_data_deletion_is_refused_and_leaves_no_record(): void
    {
        $mine = $this->connectedFor($this->t, '5551234');

        $this->postJson('/api/v1/integrations/meta/data-deletion', ['signed_request' => $this->signed(['user_id' => '5551234'], 'wrong')])
            ->assertStatus(400);

        $this->assertSame(0, MetaDeletionRequest::count());
        $this->assertSame(Integration::CONNECTED, $mine->fresh()->status);
    }

    public function test_an_unknown_deletion_code_is_a_404(): void
    {
        $this->get('/api/v1/integrations/meta/data-deletion/'.str_repeat('a', 32))->assertNotFound();
    }
}
