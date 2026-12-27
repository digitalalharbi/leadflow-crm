<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdPlatformRegistry;
use App\Domain\Integrations\IntegrationCapabilities;
use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\SourceCatchUp;
use Tests\TestCase;

/**
 * The capability matrix is what the screens tell a manager a platform can do. Each cell that can be read from code is
 * read from code here, so the matrix cannot claim what the code does not do (or hide what it does).
 */
class CapabilityMatrixAgreesWithCodeTest extends TestCase
{
    private const PLATFORMS = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'x'];

    private function matrix(): array
    {
        return (new IntegrationCapabilities)->matrix();
    }

    public function test_lead_pull_is_offered_exactly_where_the_provider_reads_leads(): void
    {
        $registry = app(ProviderRegistry::class);

        foreach (self::PLATFORMS as $platform) {
            $offered = $this->matrix()[$platform]['lead_pull']['status'] !== null;
            $this->assertSame($registry->get($platform)->pullsLeads(), $offered, "{$platform}: lead_pull in the matrix against pullsLeads() in the provider");
        }
    }

    public function test_history_import_is_offered_where_a_catch_up_can_read_it(): void
    {
        $catchUp = app(SourceCatchUp::class);

        foreach (self::PLATFORMS as $platform) {
            // X reads history through its own export windows (`x_history_from`), not through a catch-up.
            if ($platform === 'x') {
                continue;
            }

            $offered = $this->matrix()[$platform]['history_import']['status'] !== null;
            $supported = $catchUp->supports(new Integration(['provider' => IntegrationProvider::from($platform)]));
            $this->assertSame($supported, $offered, "{$platform}: history_import in the matrix against SourceCatchUp");
        }
    }

    public function test_periodic_sync_is_offered_only_where_a_campaign_adapter_is_written(): void
    {
        $adapters = app(AdPlatformRegistry::class);

        foreach (self::PLATFORMS as $platform) {
            if ($this->matrix()[$platform]['periodic_sync']['status'] !== null) {
                $this->assertTrue($adapters->get($platform)->isImplemented(), "{$platform}: periodic_sync claims a sync no adapter performs");
            }
        }
    }
}
