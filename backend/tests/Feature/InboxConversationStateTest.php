<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Read, unread, snooze and close: personal where it is personal, the team's where it is the team's, and never across workspaces. */
class InboxConversationStateTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $name, ?int $owner = null): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => $name,
            'phone' => '05'.random_int(10000000, 99999999),
            'phone_normalized' => '+9665'.random_int(10000000, 99999999),
            'assigned_to' => $owner,
        ]));
    }

    private function say(array $t, Lead $lead, string $direction, string $body = 'مرحبا'): LeadMessage
    {
        return $this->asTenant($t['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => $direction, 'channel' => 'whatsapp',
            'body' => $body, 'status' => $direction === 'inbound' ? 'received' : 'sent',
        ]));
    }

    private function state(array $t, Lead $lead, array $body, $as = null)
    {
        return $this->actingAs($as ?? $t['admin'])->postJson("/api/v1/inbox/{$lead->uuid}/state", $body);
    }

    public function test_a_new_customer_message_is_unread_until_it_is_read(): void
    {
        $t = $this->provisionTenant('Unread Co');
        $lead = $this->lead($t, 'عميل');
        $this->say($t, $lead, 'inbound');

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonPath('data.0.unread', true);
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.unread', 1);

        $this->state($t, $lead, ['action' => 'read'])->assertOk();

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonPath('data.0.unread', false);
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?unread=1')->assertJsonCount(0, 'data');

        $this->state($t, $lead, ['action' => 'unread'])->assertOk();
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?unread=1')->assertJsonCount(1, 'data');

        // A new message after reading is unread again.
        $this->state($t, $lead, ['action' => 'read'])->assertOk();
        $this->say($t, $lead, 'inbound', 'ثانية');
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.unread', 1);
    }

    public function test_reading_is_personal_to_each_person(): void
    {
        $t = $this->provisionTenant('Personal Co');
        $lead = $this->lead($t, 'عميل');
        $this->say($t, $lead, 'inbound');
        $manager = $this->makeUser($t['tenant'], Role::Manager);

        $this->state($t, $lead, ['action' => 'read']);

        $this->actingAs($manager)->getJson('/api/v1/inbox')->assertJsonPath('data.0.unread', true);
    }

    public function test_snoozed_conversations_leave_the_open_list_and_return_when_the_customer_writes(): void
    {
        $t = $this->provisionTenant('Snooze Co');
        $lead = $this->lead($t, 'مؤجّل');
        $this->say($t, $lead, 'inbound');

        $this->state($t, $lead, ['action' => 'snooze', 'until' => now()->addDay()->toIso8601String()])->assertOk();

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonCount(0, 'data');
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?state=snoozed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.lead.full_name', 'مؤجّل');
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.snoozed', 1);

        $this->travel(1)->second();
        $this->say($t, $lead, 'inbound', 'ردّوا علي');

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonCount(1, 'data');
    }

    public function test_a_snooze_that_has_ended_is_open_again(): void
    {
        $t = $this->provisionTenant('Wake Co');
        $lead = $this->lead($t, 'عميل');
        $this->say($t, $lead, 'outbound');
        $this->state($t, $lead, ['action' => 'snooze', 'until' => now()->addHour()->toIso8601String()]);

        $this->travel(2)->hours();

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonCount(1, 'data');
    }

    public function test_closing_and_reopening(): void
    {
        $t = $this->provisionTenant('Close Co');
        $lead = $this->lead($t, 'مغلق');
        $this->say($t, $lead, 'outbound');

        $this->state($t, $lead, ['action' => 'close'])->assertOk()->assertJsonPath('data.state.closed', true);
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonCount(0, 'data');
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?state=closed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.closed', true);

        $this->state($t, $lead, ['action' => 'reopen'])->assertOk();
        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertJsonCount(1, 'data');
    }

    public function test_snoozing_needs_a_future_time(): void
    {
        $t = $this->provisionTenant('Validate Co');
        $lead = $this->lead($t, 'عميل');
        $this->say($t, $lead, 'inbound');

        $this->state($t, $lead, ['action' => 'snooze'])->assertStatus(422);
        $this->state($t, $lead, ['action' => 'snooze', 'until' => now()->subHour()->toIso8601String()])->assertStatus(422);
    }

    public function test_the_row_shows_the_pipeline_stage_and_the_owner_id(): void
    {
        $t = $this->provisionTenant('Stage Co');
        $lead = $this->lead($t, 'عميل', $t['admin']->id);
        $this->say($t, $lead, 'inbound');

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')
            ->assertJsonPath('data.0.stage', 'new')
            ->assertJsonPath('data.0.owner_id', $t['admin']->uuid);
    }

    public function test_a_rep_cannot_set_state_on_a_lead_they_cannot_see(): void
    {
        $t = $this->provisionTenant('Rep Co');
        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $theirs = $this->lead($t, 'غيري');
        $this->say($t, $theirs, 'inbound');

        $this->state($t, $theirs, ['action' => 'close'], $rep)->assertNotFound();
    }

    public function test_another_workspace_cannot_read_or_change_a_conversation_by_its_uuid(): void
    {
        $a = $this->provisionTenant('Alpha State');
        $b = $this->provisionTenant('Beta State');
        $lead = $this->lead($a, 'عميل ألفا');
        $this->say($a, $lead, 'inbound');

        $this->state($b, $lead, ['action' => 'close'])->assertNotFound();
        $this->state($b, $lead, ['action' => 'read'])->assertNotFound();

        $this->actingAs($b['admin'])->getJson('/api/v1/inbox/counts')->assertJsonPath('data.unread', 0);
        $this->actingAs($b['admin'])->getJson('/api/v1/inbox?state=all')->assertJsonCount(0, 'data');

        // And a closed conversation in one workspace does not hide anything in the other.
        $this->state($a, $lead, ['action' => 'close'])->assertOk();
        $leadB = $this->lead($b, 'عميل بيتا');
        $this->say($b, $leadB, 'inbound');
        $this->actingAs($b['admin'])->getJson('/api/v1/inbox')->assertJsonCount(1, 'data');
        $this->assertDatabaseMissing('inbox_conversations', ['lead_id' => $leadB->id]);
    }
}
