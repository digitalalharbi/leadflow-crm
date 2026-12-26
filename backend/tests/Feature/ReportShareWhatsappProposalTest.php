<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A report link goes to a customer on WhatsApp only after a person approves it. The mock provider sends nothing real. */
class ReportShareWhatsappProposalTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Lead $lead;

    private string $share;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]], 200)]);
        $this->t = $this->provisionTenant('Share Wa Co');
        $this->asTenant($this->t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp', 'status' => Integration::CONNECTED,
            'config' => ['phone_number_id' => '155500'.random_int(1000, 9999)],
            'credentials' => ['access_token' => 'fake', 'verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
        $this->lead = $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'عميل تجريبي', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $this->t['admin']->id,
        ]));
        // The customer wrote first, so free text is allowed inside the window.
        $this->asTenant($this->t['tenant'], fn () => LeadMessage::create(['lead_id' => $this->lead->id, 'direction' => 'inbound', 'channel' => 'whatsapp', 'body' => 'مرحبا', 'status' => 'received']));
        $this->share = $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', ['name' => 'تقرير', 'template' => 'executive'])->assertCreated()->json('data.share.id');
    }

    private function sent(): int
    {
        return LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->count();
    }

    public function test_the_proposal_sends_nothing_until_approved_then_sends_the_link_once(): void
    {
        $id = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])
            ->assertCreated()->assertJsonPath('data.proposal.result', 'needs_human')->json('data.proposal.id');
        $this->assertSame(0, $this->sent(), 'a proposal is not a send');

        $again = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertOk();
        $this->assertSame($id, $again->json('data.proposal.id'));
        $this->assertFalse($again->json('data.proposal.created'), 'the same proposal is not stacked');

        $r = $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$id}/approve")->assertOk();
        $this->assertSame('completed', $r->json('data.result'), (string) $r->json('data.description'));
        $this->assertSame(1, $this->sent());
        $body = (string) LeadMessage::withoutGlobalScopes()->where('lead_id', $this->lead->id)->where('direction', 'outbound')->value('body');
        $this->assertStringContainsString('/r/', $body);
        $this->assertStringNotContainsString('عميل تجريبي', $body, 'no customer data in the message');

        $this->actingAs($this->t['admin'])->getJson("/api/v1/report-shares/{$this->share}/whatsapp")->assertOk()
            ->assertJsonCount(1, 'data.proposals')->assertJsonPath('data.proposals.0.state', 'sent');
        $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$id}/approve")->assertStatus(422);
        $this->assertSame(1, $this->sent(), 'a second approval sends nothing');
    }

    public function test_a_rep_cannot_approve_and_ignoring_sends_nothing(): void
    {
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $id = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertCreated()->json('data.proposal.id');

        $this->actingAs($rep)->postJson("/api/v1/automation/history/{$id}/approve")->assertForbidden();
        $this->actingAs($this->t['admin'])->getJson("/api/v1/report-shares/{$this->share}/whatsapp")->assertJsonPath('data.proposals.0.state', 'awaiting');
        $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$id}/ignore")->assertOk();
        $this->actingAs($this->t['admin'])->getJson("/api/v1/report-shares/{$this->share}/whatsapp")->assertJsonPath('data.proposals.0.state', 'rejected');
        $this->assertSame(0, $this->sent());
    }

    public function test_a_revoked_link_cannot_be_proposed_or_sent(): void
    {
        $id = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertCreated()->json('data.proposal.id');
        $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/revoke")->assertOk();

        $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertStatus(422);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$id}/approve")->assertOk()->assertJsonPath('data.result', 'failed');
        $this->assertSame(0, $this->sent());
    }

    public function test_workspace_b_can_neither_propose_with_nor_approve_workspace_as_rows(): void
    {
        $b = $this->provisionTenant('Share Wa Other');
        $id = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertCreated()->json('data.proposal.id');

        $this->actingAs($b['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertNotFound();
        $this->actingAs($b['admin'])->postJson("/api/v1/automation/history/{$id}/approve")->assertNotFound();
        $this->actingAs($b['admin'])->getJson("/api/v1/report-shares/{$this->share}/whatsapp")->assertNotFound();
        $this->assertSame(0, $this->sent());
    }

    public function test_an_expired_or_paused_link_cannot_be_proposed_and_an_approval_after_that_sends_nothing(): void
    {
        $expiring = $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', ['name' => 'تقرير مؤقت', 'template' => 'executive', 'expires_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data.share.id');
        $id = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$expiring}/whatsapp", ['lead' => $this->lead->uuid])->assertCreated()->json('data.proposal.id');

        $this->travel(2)->days();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$expiring}/whatsapp", ['lead' => $this->lead->uuid])->assertStatus(422);
        $this->actingAs($this->t['admin'])->postJson("/api/v1/automation/history/{$id}/approve")->assertOk()->assertJsonPath('data.result', 'failed');
        $this->assertSame(0, $this->sent(), 'an expired link is never sent');

        $this->travelBack();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/pause")->assertOk();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$this->share}/whatsapp", ['lead' => $this->lead->uuid])->assertStatus(422);
        $this->assertSame(0, $this->sent());
    }
}
