<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** An assistant registers, a person approves, and what comes out is a limited key that expires and can be stopped. */
class AnAssistantConnectsByApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://assistant.example/callback';

    private array $t;

    private string $client;

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Assist Co');
        $this->verifier = str_repeat('v', 64);
        $this->client = $this->postJson('/api/v1/oauth/clients', ['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]])
            ->assertCreated()->json('client_id');
    }

    private function approve(bool $write = false, ?array $tenant = null): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
        $redirect = $this->actingAs(($tenant ?? $this->t)['admin'])->postJson('/api/v1/assistant-approval', [
            'client_id' => $this->client, 'redirect_uri' => self::REDIRECT, 'code_challenge' => $challenge, 'state' => 's1', 'write' => $write,
        ])->assertOk()->json('data.redirect');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('s1', $query['state']);
        app('auth')->forgetGuards();

        return $query['code'];
    }

    private function token(array $fields)
    {
        return $this->postJson('/api/v1/oauth/token', $fields + ['client_id' => $this->client]);
    }

    private function exchange(string $code, ?string $verifier = null)
    {
        return $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier ?? $this->verifier, 'redirect_uri' => self::REDIRECT]);
    }

    private function mcp(string $token, string $method = 'tools/list')
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/v1/public/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method]);
    }

    public function test_the_addresses_are_published_and_an_unknown_caller_is_pointed_to_them(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('code_challenge_methods_supported.0', 'S256');
        $this->getJson('/.well-known/oauth-protected-resource/api/v1/public/mcp')->assertOk()->assertJsonStructure(['resource', 'authorization_servers']);

        $this->assertStringContainsString('resource_metadata=', (string) $this->mcp('nothing')->assertStatus(401)->headers->get('WWW-Authenticate'));
    }

    public function test_an_approval_gives_a_reading_key_that_renews_and_stops(): void
    {
        $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500000041', 'status' => 'new']));
        $tokens = $this->exchange($this->approve())->assertOk()->assertJsonPath('scope', 'app:read')->json();

        $names = collect($this->mcp($tokens['access_token'])->assertOk()->json('result.tools'))->pluck('name')->all();
        $this->assertContains('app_read', $names);
        $this->assertNotContains('app_change', $names);

        $this->travel(2)->hours();
        $this->mcp($tokens['access_token'])->assertStatus(401);
        $renewed = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])->assertOk()->json();
        $this->mcp($renewed['access_token'])->assertOk();
        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])->assertStatus(400);

        ApiKey::withoutGlobalScopes()->sole()->forceFill(['revoked_at' => now()])->save();
        $this->mcp($renewed['access_token'])->assertStatus(401);
        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $renewed['refresh_token']])->assertStatus(400);
    }

    public function test_a_code_works_once_and_only_with_its_verifier(): void
    {
        $stolen = $this->approve();
        $this->exchange($stolen, str_repeat('x', 64))->assertStatus(400);
        $this->exchange($stolen)->assertStatus(400);

        $code = $this->approve(true);
        $this->exchange($code)->assertOk()->assertJsonPath('scope', 'app:read app:write');
        $this->exchange($code)->assertStatus(400);
    }

    public function test_only_registered_addresses_and_only_an_admin(): void
    {
        $this->postJson('/api/v1/oauth/clients', ['redirect_uris' => ['http://evil.example/x']])->assertStatus(400);
        $body = ['client_id' => $this->client, 'redirect_uri' => 'https://evil.example/x', 'code_challenge' => str_repeat('a', 43), 'write' => true];
        $this->actingAs($this->t['admin'])->postJson('/api/v1/assistant-approval', $body)->assertStatus(422);
        $this->actingAs($this->makeUser($this->t['tenant']))->postJson('/api/v1/assistant-approval', ['redirect_uri' => self::REDIRECT] + $body)->assertForbidden();
    }
}
