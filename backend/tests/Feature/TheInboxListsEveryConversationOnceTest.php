<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One row per person, the last thing said, and only the people this user may see. */
class TheInboxListsEveryConversationOnceTest extends TestCase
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

    private function say(array $t, Lead $lead, string $direction, string $body): void
    {
        $this->asTenant($t['tenant'], fn () => LeadMessage::create([
            'lead_id' => $lead->id, 'direction' => $direction, 'channel' => 'whatsapp',
            'body' => $body, 'status' => $direction === 'inbound' ? 'received' : 'sent',
        ]));
    }

    public function test_a_conversation_is_one_row_showing_its_last_message(): void
    {
        $t = $this->provisionTenant('Inbox Co');
        $lead = $this->lead($t, 'عميل واحد');
        $this->say($t, $lead, 'outbound', 'أول رسالة');
        $this->say($t, $lead, 'inbound', 'آخر رسالة');

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.preview', 'آخر رسالة')
            ->assertJsonPath('data.0.awaiting_reply', true);
    }

    public function test_awaiting_keeps_only_the_conversations_where_the_customer_spoke_last(): void
    {
        $t = $this->provisionTenant('Awaiting Co');
        $waiting = $this->lead($t, 'ينتظر');
        $answered = $this->lead($t, 'تم الرد');
        $this->say($t, $waiting, 'inbound', 'هل ما زال متاحًا؟');
        $this->say($t, $answered, 'inbound', 'مرحبا');
        $this->say($t, $answered, 'outbound', 'أهلاً بك');

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?awaiting=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lead.full_name', 'ينتظر');
    }

    public function test_a_rep_sees_only_the_conversations_of_their_own_leads(): void
    {
        $t = $this->provisionTenant('Own Co');
        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $mine = $this->lead($t, 'عميلي', $rep->id);
        $theirs = $this->lead($t, 'عميل غيري');
        $this->say($t, $mine, 'inbound', 'رسالتي');
        $this->say($t, $theirs, 'inbound', 'رسالة غيري');

        $this->actingAs($rep)->getJson('/api/v1/inbox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lead.full_name', 'عميلي');
    }

    public function test_another_workspaces_conversations_never_appear(): void
    {
        $a = $this->provisionTenant('Alpha Inbox');
        $b = $this->provisionTenant('Beta Inbox');
        $this->say($b, $this->lead($b, 'عميل بيتا'), 'inbound', 'سري');

        $this->actingAs($a['admin'])->getJson('/api/v1/inbox')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonMissing(['full_name' => 'عميل بيتا']);
    }

    public function test_mine_and_unassigned_narrow_the_list_and_the_owner_is_shown(): void
    {
        $t = $this->provisionTenant('Owner Co');
        $rep = $this->makeUser($t['tenant'], Role::Sales);
        $mine = $this->lead($t, 'عميلي', $rep->id);
        $free = $this->lead($t, 'بلا مسؤول');
        $this->say($t, $mine, 'inbound', 'أ');
        $this->say($t, $free, 'inbound', 'ب');

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox')->assertOk()->assertJsonCount(2, 'data');

        $this->actingAs($rep)->getJson('/api/v1/inbox?mine=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lead.full_name', 'عميلي')
            ->assertJsonPath('data.0.owner', $rep->name);

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?unassigned=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lead.full_name', 'بلا مسؤول')
            ->assertJsonPath('data.0.owner', null);
    }
}
