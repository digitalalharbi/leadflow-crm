<?php

namespace Tests\Feature;

use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A card is "connected" only as far as the evidence goes: no credentials is not connected, a refused token is an error, a link with nothing received says so. */
class IntegrationStatusTruthTest extends TestCase
{
    use RefreshDatabase;

    private function card(array $t, string $provider): array
    {
        return collect($this->actingAs($t['admin'])->getJson('/api/v1/integrations')->assertOk()->json('data.integrations'))->firstWhere('provider', $provider);
    }

    private function google(array $t, array $attributes = []): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create($attributes + [
            'provider' => 'google_ads', 'name' => 'نموذج جوجل', 'status' => Integration::CONNECTED, 'is_active' => true, 'credentials' => ['google_key' => 'k'],
        ]));
    }

    public function test_every_state_says_only_what_the_evidence_supports_and_one_workspace_never_borrows_anothers(): void
    {
        $none = $this->provisionTenant('Truth None');
        $noKeys = $this->provisionTenant('Truth NoKeys');
        $linked = $this->provisionTenant('Truth Linked');
        $arrived = $this->provisionTenant('Truth Arrived');
        $refused = $this->provisionTenant('Truth Refused');

        $this->asTenant($noKeys['tenant'], fn () => Integration::create(['provider' => 'google_ads', 'name' => 'x', 'status' => Integration::NOT_CONNECTED, 'is_active' => true, 'credentials' => []]));
        $this->google($linked);
        $this->google($arrived, ['leads_received' => 3]);
        $this->google($refused, ['status' => Integration::ERROR, 'last_error' => 'Google Ads API error: 401']);

        // Nothing connected: not connected, and no evidence to speak of.
        $c = $this->card($none, 'google_ads');
        $this->assertSame('not_connected', $c['status']);
        $this->assertNull($c['evidence']);

        // A row without the key it needs is "configuration required", never "connected".
        $c = $this->card($noKeys, 'google_ads');
        $this->assertSame('configuration_required', $c['status']);

        // Linked and holding its key, but nothing has arrived: connected as a link, with no proof.
        $c = $this->card($linked, 'google_ads');
        $this->assertSame('connected', $c['status']);
        $this->assertSame('none', $c['evidence']);

        // Something really arrived.
        $c = $this->card($arrived, 'google_ads');
        $this->assertSame('connected', $c['status']);
        $this->assertSame('received', $c['evidence']);

        // The platform refused the token: an error, not a green card.
        $this->assertSame('error', $this->card($refused, 'google_ads')['status']);
    }
}
