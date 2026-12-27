<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /onboarding/test-lead/{uuid} reads the setup diagnostic's own lead and nothing else: a real lead of the
 * workspace, or any lead of another workspace, answers 404 and never returns its name.
 */
class TestLeadShowOnlyTestLeadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_real_lead_or_another_workspaces_lead_is_not_readable_through_the_test_lead_route(): void
    {
        $a = $this->provisionTenant('Test Lead A');
        $b = $this->provisionTenant('Test Lead B');

        $real = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'Caller 0551239876', 'phone' => '0551239876', 'phone_normalized' => '+966551239876', 'status' => 'new']));
        $other = $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));

        $this->actingAs($a['admin']);
        $res = $this->getJson("/api/v1/onboarding/test-lead/{$real->uuid}")->assertNotFound();
        $this->assertStringNotContainsString('551239876', $res->getContent());

        $this->app['auth']->forgetGuards();
        $this->actingAs($a['admin'])->getJson("/api/v1/onboarding/test-lead/{$other->uuid}")->assertNotFound();
    }
}
