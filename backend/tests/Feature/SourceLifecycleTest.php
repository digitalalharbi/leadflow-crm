<?php

namespace Tests\Feature;

use App\Domain\Integrations\IntegrationCapabilities;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Connect, probe, sync, errors, retry for the sources that are not ad platforms: honest, per workspace, and never invented. */
class SourceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Life Alpha');
        $this->b = $this->provisionTenant('Life Beta');
    }

    private function read(array $t): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/integrations/hub/lifecycle')->assertOk()->json('data.sources');
    }

    public function test_a_source_with_nothing_connected_waits_for_credentials_and_what_cannot_be_done_says_why(): void
    {
        $sources = $this->read($this->a);

        $this->assertSame(IntegrationCapabilities::AWAITING, $sources['whatsapp']['status']);
        $this->assertSame(IntegrationCapabilities::AWAITING, $sources['calls']['stages']['connect']['status']);
        // A stage the source cannot do has a reason, never a status.
        $this->assertNull($sources['calls']['stages']['probe']['status']);
        $this->assertSame('not_built', $sources['calls']['stages']['probe']['reason']);
        $this->assertNull($sources['external_crm']['stages']['connect']['status']);
        $this->assertSame('use_webhook_or_api', $sources['external_crm']['stages']['connect']['reason']);
        // Only what the repository's own record proved reads VERIFIED, and nothing reads LIVE_VERIFIED.
        $this->assertSame(IntegrationCapabilities::VERIFIED, $sources['landing_form']['stages']['sync']['status']);

        foreach ($sources as $source) {
            foreach ($source['stages'] as $stage) {
                $this->assertNotSame('LIVE_VERIFIED', $stage['status']);
            }
        }
    }

    public function test_one_workspaces_connection_never_changes_what_another_workspace_reads(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::TwilioVoice, 'name' => 'Calls', 'status' => Integration::CONNECTED, 'credentials' => ['account_sid' => 'x'], 'is_active' => true,
        ]));

        $this->assertSame(IntegrationCapabilities::IMPLEMENTED, $this->read($this->a)['calls']['status']);
        $this->assertSame(IntegrationCapabilities::AWAITING, $this->read($this->b)['calls']['status']);
    }

    public function test_the_lifecycle_is_closed_to_a_person_who_may_not_read_integrations(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($rep)->getJson('/api/v1/integrations/hub/lifecycle')->assertForbidden();
    }
}
