<?php

namespace Tests\Feature;

use App\Models\WhatsappEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A delivery to the inbound-mail address with the wrong secret is counted, belongs to no workspace and stores nothing of the request. */
class EmailInboundRefusalTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_wrong_secret_is_refused_and_tallied_once_with_no_secret_and_no_content(): void
    {
        config(['services.email_inbound.secret' => 'right-secret']);

        foreach (['wrong-1', 'wrong-2', 'wrong-3'] as $guess) {
            $this->postJson('/api/v1/integrations/email/inbound/'.$guess, ['From' => 'x@example.test', 'TextBody' => 'مرحبا محتوى رسالة'])->assertNotFound();
        }

        $rows = DB::table('whatsapp_events')->where('event_type', 'rejected')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(3, (int) $rows[0]->occurrences);
        $this->assertNull($rows[0]->tenant_id);
        $dump = json_encode($rows);
        foreach (['wrong-1', 'wrong-2', 'wrong-3', 'right-secret', 'x@example.test', 'محتوى'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump);
        }
        $this->assertSame(0, DB::table('lead_messages')->count());
    }

    public function test_the_right_secret_is_not_counted_and_no_workspace_sees_a_refusal(): void
    {
        config(['services.email_inbound.secret' => 'right-secret']);
        $a = $this->provisionTenant('Em A');
        $b = $this->provisionTenant('Em B');

        // A real body: an empty one from a proven sender is counted on its own as malformed.
        $this->postJson('/api/v1/integrations/email/inbound/right-secret', ['From' => 'x@example.test', 'TextBody' => 'مرحبا'])->assertSuccessful();
        $this->postJson('/api/v1/integrations/email/inbound/nope', [])->assertNotFound();

        $this->assertSame(1, (int) DB::table('whatsapp_events')->where('event_type', 'rejected')->sum('occurrences'));

        foreach ([$a, $b] as $t) {
            $this->assertSame(0, $this->asTenant($t['tenant'], fn () => WhatsappEvent::query()->where('event_type', 'rejected')->count()));
            $board = $this->actingAs($t['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data');
            $this->assertStringNotContainsString('email_inbound_bad_secret', json_encode($board));
        }

        $owner = $this->makePlatformOwner();
        $this->actingAs($owner)->getJson('/api/v1/super-admin/service-health')->assertOk()->assertJsonPath('data.signatures.rejected_7d', 1);
        $this->actingAs($a['admin'])->getJson('/api/v1/super-admin/service-health')->assertNotFound();
    }
}
