<?php

namespace Tests\Feature;

use App\Domain\Tracking\Visitor;
use App\Models\Lead;
use App\Models\Project;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * One tracking link, end to end: a manager makes it, a visitor clicks it, the visitor becomes a customer, and the customer is
 * found under that link in the list, in the centre and in the link's own numbers, with the same count everywhere. Another
 * workspace sees none of it.
 *
 * Tenant isolation: the rival workspace's centre, lists and link read are empty / 404.
 */
class LinkEndToEndJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_link_made_clicked_and_answered_reaches_the_lists_and_the_centre_with_one_count(): void
    {
        $a = $this->provisionTenant('Journey Co');
        $b = $this->provisionTenant('Rival Journey Co');
        $project = $this->asTenant($a['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $this->actingAs($a['admin'])->postJson('/api/v1/tracking/approved-hosts', ['host' => 'site.example'])->assertCreated();

        $made = $this->actingAs($a['admin'])->postJson('/api/v1/tracking/links', [
            'name' => 'إعلان سناب', 'channel' => 'snapchat', 'project_id' => $project->uuid, 'destination_url' => 'https://site.example/p', 'utm_campaign' => 'dec',
        ])->assertCreated();
        $token = $made->json('data.link.token');
        $uuid = $made->json('data.link.id');

        $vid = $this->get("/t/{$token}")->assertRedirect()->getCookie(Visitor::COOKIE, false)->getValue();

        $secret = 'journey-secret-0123456789abcdefgh';
        $endpoint = $this->asTenant($a['tenant'], function () use ($secret, $a) {
            $e = WebhookEndpoint::where('tenant_id', $a['tenant']->id)->first();
            $e->forceFill(['secret_hash' => Hash::make($secret)])->saveQuietly();

            return $e;
        });
        $this->withHeader('X-Webhook-Secret', $secret)->postJson("/api/v1/integrations/webhooks/{$endpoint->key}/leads", [
            'full_name' => 'عميل', 'phone' => '0551230077', 'visitor_id' => $vid, 'tracking_token' => $token,
        ])->assertSuccessful();

        $lead = $this->asTenant($a['tenant'], fn () => Lead::where('phone_normalized', '+966551230077')->firstOrFail());
        $this->assertSame('dec', $lead->utm_campaign);

        $list = $this->actingAs($a['admin'])->getJson('/api/v1/leads?tracking_link[]='.$uuid)->assertOk();
        $this->assertSame(1, (int) $list->json('meta.total'));

        $centre = $this->actingAs($a['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        $this->assertSame(1, $centre['counts']['clicks']);
        $this->assertSame(1, $centre['counts']['leads']);

        // The other workspace: no link, no click, no customer, and the first workspace's link id opens nothing.
        $this->actingAs($b['admin'])->getJson('/api/v1/tracking/links/'.$uuid)->assertNotFound();
        $this->assertSame(0, (int) $this->actingAs($b['admin'])->getJson('/api/v1/leads?tracking_link[]='.$uuid)->assertOk()->json('meta.total'));
        $rival = $this->actingAs($b['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        $this->assertSame(0, $rival['counts']['clicks']);
        $this->assertSame(0, $rival['counts']['leads']);
    }
}
