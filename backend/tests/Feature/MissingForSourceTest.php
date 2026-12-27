<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What a source still lacks is told as names, to an admin only, and never carries a value. */
class MissingForSourceTest extends TestCase
{
    use RefreshDatabase;

    private function card(array $t, string $provider, ?User $as = null): ?array
    {
        $cards = $this->actingAs($as ?? $t['admin'])->getJson('/api/v1/integrations')->assertOk()->json('data.integrations');

        return collect($cards)->firstWhere('provider', $provider);
    }

    public function test_an_admin_sees_names_of_what_is_missing_per_workspace_and_no_value(): void
    {
        $a = $this->provisionTenant('Miss A');
        $b = $this->provisionTenant('Miss B');
        $this->asTenant($a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::TikTok, 'name' => 'TikTok', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'SUPER-SECRET-VALUE-123', 'advertiser_id' => 'adv'],
        ]));

        // Workspace A approved its connection; B did not. Either way the platform's own app is the owner's to register.
        $this->assertNotContains('workspace_approval', $this->card($a, 'tiktok')['missing']);
        $this->assertContains('workspace_approval', $this->card($b, 'tiktok')['missing']);

        foreach ($this->actingAs($a['admin'])->getJson('/api/v1/integrations')->assertOk()->json('data.integrations') as $card) {
            $this->assertIsArray($card['missing']);
            foreach ($card['missing'] as $name) {
                $this->assertMatchesRegularExpression('/^[a-z_]{1,40}$/', $name, 'names only, never a value');
            }
        }
        $this->assertStringNotContainsString('SUPER-SECRET-VALUE-123', $this->actingAs($a['admin'])->getJson('/api/v1/integrations')->getContent());

    }

    public function test_a_manager_gets_no_list_and_a_rep_is_refused(): void
    {
        $a = $this->provisionTenant('Miss C');
        $manager = $this->makeUser($a['tenant'], Role::Manager);
        $rep = $this->makeUser($a['tenant'], Role::Sales);

        $res = $this->actingAs($manager)->getJson('/api/v1/integrations');
        if ($res->status() === 200) {
            foreach ($res->json('data.integrations') as $card) {
                $this->assertArrayNotHasKey('missing', $card);
            }
        } else {
            $res->assertForbidden();
        }

        $this->actingAs($rep)->getJson('/api/v1/integrations')->assertForbidden();
    }
}
