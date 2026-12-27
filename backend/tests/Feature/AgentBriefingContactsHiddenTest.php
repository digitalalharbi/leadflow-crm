<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * The agents' briefings and reports are read with the rights of the person who opens them: a role without the
 * contact right (finance, marketing manager) never receives a phone or an e-mail, even typed into a lead's name,
 * and another workspace's lead never shows up.
 */
class AgentBriefingContactsHiddenTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '551239876';

    public function test_a_role_without_contacts_gets_agent_output_without_numbers_and_only_its_workspace(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Agent Contacts A');
        $b = $this->provisionTenant('Agent Contacts B');
        $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'Caller 0'.self::PHONE, 'phone' => '0'.self::PHONE, 'phone_normalized' => '+966'.self::PHONE, 'email' => 'private.person@example.test', 'status' => 'new']));
        $this->asTenant($b['tenant'], fn () => Lead::create(['full_name' => 'OTHER-WORKSPACE-LEAD', 'phone' => '0501112233', 'phone_normalized' => '+966501112233', 'status' => 'new']));

        $paths = ['/api/v1/agents', '/api/v1/agents/briefings/today', '/api/v1/agents/briefings/lost-risk', '/api/v1/agents/briefings/conversion', '/api/v1/agent-reports'];

        foreach (['finance', 'marketing_manager'] as $role) {
            $user = User::factory()->create(['tenant_id' => $a['tenant']->id, 'role' => $role]);

            foreach ($paths as $path) {
                $this->app['auth']->forgetGuards();
                $res = $this->actingAs($user)->getJson($path);
                $res->assertOk();
                $body = $res->getContent();
                $this->assertStringNotContainsString(self::PHONE, $body, "{$role} {$path}: a phone number");
                $this->assertStringNotContainsString('private.person', $body, "{$role} {$path}: an e-mail");
                $this->assertStringNotContainsString('OTHER-WORKSPACE-LEAD', $body, "{$role} {$path}: another workspace");
            }
        }
    }
}
