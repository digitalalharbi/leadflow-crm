<?php

namespace Tests\Feature;

use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The conversation board: counts that equal the list each chip opens, the answer clock on a card, and a reply that
 * can never carry an unfilled placeholder. WhatsApp runs on the mock provider; nothing here reaches a customer.
 */
class InboxBoardTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, string $name, ?int $owner = null, array $extra = []): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create([
            'full_name' => $name,
            'phone' => '05'.random_int(10000000, 99999999),
            'phone_normalized' => '+9665'.random_int(10000000, 99999999),
            'assigned_to' => $owner,
        ] + $extra));
    }

    private function say(array $t, Lead $lead, string $direction, string $channel = 'whatsapp', ?\DateTimeInterface $at = null): void
    {
        $this->asTenant($t['tenant'], function () use ($lead, $direction, $channel, $at) {
            $message = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => $direction, 'channel' => $channel,
                'body' => 'نص', 'status' => $direction === 'inbound' ? 'received' : 'sent',
            ]);

            if ($at) {
                $message->forceFill(['created_at' => $at])->save();
            }
        });
    }

    public function test_every_chip_count_equals_the_length_of_the_list_it_opens(): void
    {
        $t = $this->provisionTenant('Board Co');
        $rep = $this->makeUser($t['tenant'], Role::Sales);

        $this->say($t, $this->lead($t, 'واتساب بلا مسؤول'), 'inbound');
        $this->say($t, $this->lead($t, 'بريد بلا مسؤول'), 'inbound', 'email');
        $this->say($t, $this->lead($t, 'واتساب مردود عليه', $rep->id), 'outbound');
        $this->say($t, $this->lead($t, 'واتساب لي', $t['admin']->id), 'inbound');

        $counts = $this->actingAs($t['admin'])->getJson('/api/v1/inbox/counts')->assertOk()->json('data');

        foreach (['channel' => ['all', 'whatsapp', 'email'], 'who' => ['all', 'mine', 'unassigned'], 'show' => ['all', 'awaiting', 'unread'], 'where' => ['open', 'snoozed', 'closed']] as $row => $keys) {
            foreach ($keys as $key) {
                $query = match ($row) {
                    'channel' => $key === 'all' ? '' : "channel={$key}",
                    'who' => $key === 'all' ? '' : "{$key}=1",
                    'show' => $key === 'all' ? '' : "{$key}=1",
                    'where' => $key === 'open' ? '' : "state={$key}",
                };

                $this->actingAs($t['admin'])->getJson('/api/v1/inbox?per_page=100&'.$query)
                    ->assertOk()
                    ->assertJsonCount($counts[$row][$key], 'data');
            }
        }

        $this->assertSame(4, $counts['channel']['all']);
        $this->assertSame(1, $counts['channel']['email']);
        $this->assertSame(1, $counts['who']['mine']);
        $this->assertSame(2, $counts['who']['unassigned']);
    }

    public function test_a_chip_count_holds_the_other_rows_at_what_is_chosen(): void
    {
        $t = $this->provisionTenant('Held Co');
        $this->say($t, $this->lead($t, 'ينتظر واتساب'), 'inbound');
        $this->say($t, $this->lead($t, 'ينتظر بريد'), 'inbound', 'email');
        $this->say($t, $this->lead($t, 'تم الرد بريد'), 'outbound', 'email');

        $counts = $this->actingAs($t['admin'])->getJson('/api/v1/inbox/counts?awaiting=1')->assertOk()->json('data');

        // With "waiting for us" chosen, the email chip counts only the email conversations that wait.
        $this->assertSame(1, $counts['channel']['email']);
        $this->assertSame(2, $counts['channel']['all']);

        $this->actingAs($t['admin'])->getJson('/api/v1/inbox?awaiting=1&channel=email')->assertJsonCount(1, 'data');
    }

    public function test_another_workspaces_threads_never_reach_the_counts_or_the_preview(): void
    {
        $a = $this->provisionTenant('Alpha Board');
        $b = $this->provisionTenant('Beta Board');
        $foreign = $this->lead($b, 'عميل بيتا');
        $this->say($b, $foreign, 'inbound');
        $this->say($b, $this->lead($b, 'عميل بيتا الثاني'), 'inbound', 'email');

        $counts = $this->actingAs($a['admin'])->getJson('/api/v1/inbox/counts')->assertOk()->json('data');

        $this->assertSame(0, $counts['channel']['all']);
        $this->assertSame(0, $counts['who']['unassigned']);
        $this->assertSame(0, $counts['unread']);

        $this->actingAs($a['admin'])->getJson('/api/v1/inbox')->assertJsonCount(0, 'data')->assertJsonMissing(['full_name' => 'عميل بيتا']);

        // A valid uuid of the other workspace answers as if it did not exist.
        $this->actingAs($a['admin'])->postJson("/api/v1/leads/{$foreign->uuid}/messages/preview", ['body' => 'هلا {{name}}'])->assertNotFound();
        $this->actingAs($a['admin'])->postJson("/api/v1/leads/{$foreign->uuid}/messages", ['body' => 'هلا'])->assertNotFound();
    }

    public function test_a_card_carries_the_answer_clock_only_while_the_customer_waits(): void
    {
        $t = $this->provisionTenant('Clock Co');
        $late = $this->lead($t, 'تأخر');
        $fresh = $this->lead($t, 'جديد');
        $done = $this->lead($t, 'تم الرد');
        $this->say($t, $late, 'inbound', 'whatsapp', now()->subHours(3));
        $this->say($t, $fresh, 'inbound', 'whatsapp', now()->subMinute());
        $this->say($t, $done, 'outbound');

        $rows = collect($this->actingAs($t['admin'])->getJson('/api/v1/inbox?per_page=100')->assertOk()->json('data'))->keyBy('lead.full_name');

        $this->assertSame('breached', $rows['تأخر']['sla']['state']);
        $this->assertLessThan(0, $rows['تأخر']['sla']['minutes_left']);
        $this->assertSame('ok', $rows['جديد']['sla']['state']);
        // Nobody owes this customer an answer: a dash on the card, not a clock.
        $this->assertNull($rows['تم الرد']['sla']);
    }

    public function test_the_preview_fills_a_draft_for_this_lead_and_names_what_it_had_to_drop(): void
    {
        $t = $this->provisionTenant('Preview Co');
        $lead = $this->lead($t, 'سلمان العتيبي');

        $this->actingAs($t['admin'])
            ->postJson("/api/v1/leads/{$lead->uuid}/messages/preview", ['body' => 'هلا {{name}}، مدينتك {{city}}'])
            ->assertOk()
            ->assertJsonPath('data.body', 'هلا سلمان، مدينتك')
            ->assertJsonPath('data.dropped', ['city']);

        // A fallback written by the author is an answer, not a gap.
        $this->actingAs($t['admin'])
            ->postJson("/api/v1/leads/{$lead->uuid}/messages/preview", ['body' => 'في {{city|مدينتك}}'])
            ->assertOk()
            ->assertJsonPath('data.dropped', []);
    }

    public function test_an_edited_whatsapp_draft_never_leaves_with_a_placeholder_in_it(): void
    {
        $t = $this->provisionTenant('Send Co');
        $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => IntegrationProvider::Whatsapp, 'name' => 'WhatsApp Business', 'status' => Integration::CONFIGURATION_REQUIRED,
            'config' => ['phone_number_id' => '1555000999'], 'credentials' => ['verify_token' => 'v', 'app_secret' => 's'], 'is_active' => true,
        ]));
        $lead = $this->lead($t, 'ماجد الحربي');

        $this->actingAs($t['admin'])
            ->postJson("/api/v1/leads/{$lead->uuid}/messages", ['body' => 'هلا {{name}} في {{city}} {{typo'])
            ->assertCreated();

        $sent = $this->asTenant($t['tenant'], fn () => LeadMessage::query()->where('lead_id', $lead->id)->latest('id')->value('body'));
        $this->assertStringStartsWith('هلا ماجد', $sent);
        $this->assertStringNotContainsString('{{', $sent);
    }
}
