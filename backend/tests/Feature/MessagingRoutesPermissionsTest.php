<?php

namespace Tests\Feature;

use App\Domain\Mail\DnsLookup;
use App\Enums\Role;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every messaging route a person with only the studio screen (`automation.view`) can reach says what it is: the
 * reads answer, and what sends, writes, approves or touches the provider's credentials is refused with a 403 the
 * screen turns into a clear message. The WhatsApp provider routes are admin-only by design (they hold credentials).
 *
 * Tenant isolation: `test_another_workspace_cannot_read_or_decide_a_campaign` names workspace A's campaign from B.
 */
class MessagingRoutesPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Routes A');
        $this->b = $this->provisionTenant('Routes B');
    }

    private function studioOnly(): User
    {
        $id = $this->actingAs($this->a['admin'])->postJson('/api/v1/access/roles', ['name' => 'استوديو فقط', 'base_role' => 'marketing_manager', 'grants' => ['automation' => ['view']]])->assertCreated()->json('data.role.id');
        $user = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($this->a['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $id])->assertOk();

        return $user->fresh();
    }

    private function fakeDns(): void
    {
        $this->app->instance(DnsLookup::class, new class extends DnsLookup
        {
            public function __construct() {}

            public function __invoke(string $host, int $type): array
            {
                return [];
            }
        });
    }

    private function campaign(): string
    {
        $template = $this->asTenant($this->a['tenant'], fn () => MessageTemplate::create(['name' => 'عرض', 'channel' => 'email', 'subject' => 'أهلاً', 'body' => 'مرحباً']));

        return $this->actingAs($this->a['admin'])->postJson('/api/v1/message-campaigns', ['name' => 'حملة', 'template_uuid' => $template->uuid])->assertCreated()->json('data.campaign.uuid');
    }

    public function test_the_studio_reads_answer_and_every_write_or_send_is_refused(): void
    {
        $user = $this->studioOnly();
        $this->fakeDns();

        $this->actingAs($user)->getJson('/api/v1/messaging/sender-domain')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/messaging/delivery')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/messaging/delivery/leads?channel=email&group=opt_out')->assertForbidden();
        $this->actingAs($user)->getJson('/api/v1/email-messages')->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-campaigns/audience', ['filters' => []])->assertOk();

        $this->actingAs($user)->postJson('/api/v1/messaging/test-send', [])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-campaigns', ['name' => 'x', 'template_uuid' => '00000000-0000-4000-8000-000000000000'])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-campaigns/00000000-0000-4000-8000-000000000000/approve', ['audience_count' => 1])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-campaigns/00000000-0000-4000-8000-000000000000/cancel')->assertForbidden();
        $this->actingAs($user)->putJson('/api/v1/message-campaigns/00000000-0000-4000-8000-000000000000/steps', ['steps' => []])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/message-campaigns/00000000-0000-4000-8000-000000000000/resend-failed')->assertForbidden();
    }

    public function test_the_whatsapp_provider_routes_are_for_the_admin_alone(): void
    {
        $user = $this->studioOnly();

        foreach (['/api/v1/integrations/whatsapp', '/api/v1/integrations/whatsapp/templates', '/api/v1/integrations/whatsapp/reviews'] as $url) {
            $this->actingAs($user)->getJson($url)->assertForbidden();
        }
        $this->actingAs($user)->postJson('/api/v1/integrations/whatsapp/test', [])->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/integrations/whatsapp/rotate-verify-token', [])->assertForbidden();
        $this->actingAs($user)->deleteJson('/api/v1/integrations/whatsapp')->assertForbidden();

        // A manager of the leads who is not an admin is refused by the policy too, with the same answer.
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);
        $this->actingAs($manager)->getJson('/api/v1/integrations/whatsapp/templates')->assertForbidden();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/whatsapp/templates')->assertStatus(422);
    }

    public function test_another_workspace_cannot_read_or_decide_a_campaign(): void
    {
        $uuid = $this->campaign();

        $this->actingAs($this->b['admin'])->getJson("/api/v1/message-campaigns/{$uuid}/report")->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/approve", ['audience_count' => 0])->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/message-campaigns/{$uuid}/cancel")->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson("/api/v1/message-campaigns/{$uuid}/report")->assertOk();
    }
}
