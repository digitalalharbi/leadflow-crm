<?php

namespace Tests\Feature;

use App\Domain\Access\RoutePermission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * The studio permission opens campaign reads for someone who sees every lead, and never for someone limited to their own.
 * Both layers (the route gate and the controller) answer the same, so a refusal is the gate's, not a surprise inside.
 */
class CampaignsGateAgreesTest extends TestCase
{
    use RefreshDatabase;

    private function holder(array $t, string $base): User
    {
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/access/roles', ['name' => 'استوديو '.$base, 'base_role' => $base, 'grants' => ['automation' => ['view']]])->assertCreated()->json('data.role.id');
        $user = $this->makeUser($t['tenant'], Role::Sales);
        $this->actingAs($t['admin'])->patchJson("/api/v1/users/{$user->uuid}", ['access_role_id' => $id])->assertOk();

        return $user->fresh();
    }

    public function test_the_studio_permission_opens_campaign_reads_only_for_a_role_that_sees_every_lead(): void
    {
        $a = $this->provisionTenant('Gate A');
        $b = $this->provisionTenant('Gate B');
        $wide = $this->holder($a, 'marketing_manager');
        $narrow = $this->holder($a, 'sales');
        $otherWide = $this->holder($b, 'marketing_manager');

        $this->app['auth']->forgetGuards();
        $this->actingAs($wide)->getJson('/api/v1/message-campaigns')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($narrow)->getJson('/api/v1/message-campaigns')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($narrow)->postJson('/api/v1/message-campaigns/audience', ['filters' => []])->assertForbidden();

        // The rest of the studio stays open to the narrow role: saved messages and previews carry no customer.
        $this->app['auth']->forgetGuards();
        $this->actingAs($narrow)->getJson('/api/v1/message-templates?channel=email')->assertOk();

        // Another workspace's holder sees only that workspace's campaigns (none here).
        $this->app['auth']->forgetGuards();
        $this->actingAs($otherWide)->getJson('/api/v1/message-campaigns')->assertOk()->assertJsonCount(0, 'data.campaigns');
    }

    public function test_the_other_studio_reads_follow_the_same_rule_for_two_custom_roles(): void
    {
        $a = $this->provisionTenant('Gate C');
        $wide = $this->holder($a, 'marketing_manager');
        $narrow = $this->holder($a, 'sales');

        foreach (['message-templates/library', 'message-templates/gallery', 'messaging/sender-domain', 'communications/centre'] as $path) {
            $wideGate = RoutePermission::alsoGrantedBy($this->requestFor($wide, $path));
            $narrowGate = RoutePermission::alsoGrantedBy($this->requestFor($narrow, $path));

            $this->assertSame(['automation.view'], $wideGate, "the wide role should be let in to {$path}");
            // communications/* is open to anyone who is not an external collaborator; the other three need every lead.
            $this->assertSame(str_starts_with($path, 'communications/') ? ['automation.view'] : [], $narrowGate, "the narrow role at {$path}");
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs($wide)->getJson('/api/v1/message-templates/library')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($narrow)->getJson('/api/v1/message-templates/library')->assertForbidden();
    }

    private function requestFor(User $user, string $path): Request
    {
        $request = Request::create('/api/v1/'.$path, 'GET');
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
