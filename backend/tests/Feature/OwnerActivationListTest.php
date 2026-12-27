<?php

namespace Tests\Feature;

use App\Domain\Integrations\IntegrationCapabilities;
use App\Domain\Platform\PlatformAppCatalog;
use App\Services\Integrations\Providers\GoogleAdsLeadProvider;
use App\Services\Integrations\Providers\GoogleSheetsProvider;
use App\Services\Integrations\Providers\LinkedInLeadProvider;
use App\Services\Integrations\Providers\MetaLeadProvider;
use App\Services\Integrations\Providers\SnapchatLeadProvider;
use App\Services\Integrations\Providers\TikTokLeadProvider;
use App\Services\Integrations\Providers\XLeadProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/redesign/M3_OWNER_ACTIVATION_LIST.md says what the owner must enter, per source. It is only worth reading while it
 * is true, so this reads it: every platform's status, every console key and every per-workspace credential written there
 * is the one the code answers with, for two workspaces alike. Names only: no value is read or written.
 */
class OwnerActivationListTest extends TestCase
{
    use RefreshDatabase;

    private function doc(): string
    {
        $path = base_path('../docs/redesign/M3_OWNER_ACTIVATION_LIST.md');
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return array<string, string> platform => its table row, for rows opening with the platform's own key */
    private function rows(string $doc): array
    {
        $rows = [];

        foreach (explode("\n", $doc) as $line) {
            if (preg_match('/^\| `([a-z_]+)` \|/', $line, $m)) {
                // The console table (section 1) comes first; the per-source table is the later row of the same key, and wins.
                $rows[$m[1]] = $line;
            }
        }

        return $rows;
    }

    public function test_every_platform_status_in_the_list_is_the_one_the_server_reports_for_either_workspace(): void
    {
        config(['integrations.meta.app_id' => null, 'integrations.meta.app_secret' => null]);
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Beta');
        $rows = $this->rows($this->doc());

        foreach ([$a, $b] as $workspace) {
            $summary = $this->actingAs($workspace['admin'])->getJson('/api/v1/integrations/capabilities')->assertOk()->json('data.summary');

            foreach (IntegrationCapabilities::platforms() as $platform) {
                $this->assertArrayHasKey($platform, $rows, "$platform has no row in the activation list");
                $this->assertStringContainsString($summary[$platform]['status'], $rows[$platform], "$platform: the list and the server disagree on its status");
            }
        }

        // Nothing is claimed live.
        $this->assertStringNotContainsString('| LIVE_VERIFIED', $this->doc());
    }

    public function test_the_console_keys_the_list_names_are_exactly_the_ones_each_app_requires(): void
    {
        $doc = $this->doc();

        foreach (PlatformAppCatalog::providers() as $provider) {
            foreach (PlatformAppCatalog::keys($provider) as $key) {
                $this->assertStringContainsString("`$key`", $doc, "$provider: console key $key is missing from the list");
            }
        }

        // The keys it says the owner still lacks are the same names, for both workspaces, and never a value.
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Beta');
        $needs = fn (array $w) => $this->actingAs($w['admin'])->getJson('/api/v1/integrations/capabilities')->assertOk()->json('data.summary');
        $forA = $needs($a);
        $forB = $needs($b);

        $this->assertSame($forA, $forB, 'the owner list is the platform’s, the same for every workspace');

        foreach ($forA as $platform => $row) {
            foreach ($row['owner_needs'] as $key) {
                $this->assertStringContainsString("`$key`", $doc, "$platform: $key is needed by the server but not in the list");
            }
        }
    }

    public function test_the_credentials_each_workspace_must_give_a_source_are_the_ones_the_provider_asks_for(): void
    {
        $rows = $this->rows($this->doc());
        $providers = [
            'meta' => new MetaLeadProvider,
            'tiktok' => new TikTokLeadProvider,
            'snapchat' => new SnapchatLeadProvider,
            'linkedin' => new LinkedInLeadProvider,
            'google_ads' => new GoogleAdsLeadProvider,
            'x' => new XLeadProvider,
        ];

        foreach ($providers as $platform => $provider) {
            foreach ($provider->requiredCredentials() as $credential) {
                $this->assertStringContainsString("`$credential`", $rows[$platform], "$platform: $credential is asked for by the provider but not in the list");
            }
        }

        foreach ((new GoogleSheetsProvider)->requiredCredentials() as $credential) {
            $this->assertStringContainsString("`$credential`", $this->doc());
        }
    }
}
