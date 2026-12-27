<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Services\Email\EmailSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A provider's bounce names an address, not a workspace. Two workspaces may hold the same address; the bounce lands
 * on the one that wrote to it last and never on both, and what happens in one is invisible to the other.
 */
class EmailBounceTwoWorkspacesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_bounce_for_an_address_held_by_two_workspaces_stops_only_the_one_that_wrote_last(): void
    {
        $this->fakeMailer();
        config(['services.email_inbound.domain' => 'reply.muhtam.test', 'services.email_inbound.secret' => 'inbound-secret']);
        $a = $this->provisionTenant('Bounce A');
        $b = $this->provisionTenant('Bounce B');
        $lead = fn (array $t) => $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => 'نوف', 'email' => 'shared@example.com', 'phone' => '+966551110000', 'phone_normalized' => '+966551110000', 'status' => 'contacted',
            'assigned_to' => $t['admin']->id,
        ]));
        $la = $lead($a);
        $lb = $lead($b);
        $this->asTenant($a['tenant'], fn () => app(EmailSender::class)->send($la, 'من أ', 'مرحبًا'));
        $this->asTenant($b['tenant'], fn () => app(EmailSender::class)->send($lb, 'من ب', 'مرحبًا'));

        $this->postJson('/api/v1/integrations/email/inbound/inbound-secret', ['RecordType' => 'Bounce', 'Type' => 'HardBounce', 'Email' => 'shared@example.com'])
            ->assertOk()->assertJsonPath('data.bounces', 1);

        $this->assertNotNull($this->asTenant($b['tenant'], fn () => $lb->fresh()->email_bounced_at));
        $this->assertNull($this->asTenant($a['tenant'], fn () => $la->fresh()->email_bounced_at));
    }
}
