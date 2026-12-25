<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageCampaign;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The communications centre's decision cards. Fake providers only: nothing here reaches a person.
 * Tenant isolation: `test_another_workspaces_conversations_are_never_counted` proves workspace A's cards never count workspace B.
 */
class CommunicationsCentreBoardTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Centre A');
        $this->b = $this->provisionTenant('Centre B');
    }

    private function conversation(array $t, MessageDirection $dir, array $leadExtra = [], string $provider = 'mock', ?MessageStatus $status = null, ?string $at = null): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($dir, $leadExtra, $provider, $status, $at) {
            $lead = Lead::create($leadExtra + [
                'full_name' => 'عميل تجريبي', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New,
            ]);
            $m = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => $dir, 'channel' => MessageChannel::Whatsapp, 'provider' => $provider, 'message_type' => 'text', 'body' => 'نص',
                'status' => $status ?? ($dir === MessageDirection::Inbound ? MessageStatus::Received : MessageStatus::Sent),
            ]);
            if ($at) {
                $m->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            }

            return $lead;
        });
    }

    private function draft(array $t, string $name): MessageCampaign
    {
        return $this->asTenant($t['tenant'], function () use ($t, $name) {
            $template = MessageTemplate::create(['name' => 'قالب '.$name, 'body' => 'أهلًا', 'channel' => 'email', 'subject' => 'عنوان', 'purpose' => 'welcome', 'is_active' => true]);

            return MessageCampaign::create(['name' => $name, 'message_template_id' => $template->id, 'status' => 'draft', 'audience_count' => 3, 'created_by' => $t['admin']->id]);
        });
    }

    private function cards(array $t): array
    {
        $data = $this->actingAs($t['admin'])->getJson('/api/v1/communications/centre')->assertOk()->json('data');

        return ['all' => $data, 'by' => collect($data['cards'])->keyBy('key')->all()];
    }

    public function test_an_empty_workspace_asks_for_nothing_but_its_channels(): void
    {
        $r = $this->cards($this->a);

        $this->assertSame('ok', $r['by']['waiting']['tone']);
        $this->assertSame(0, $r['by']['waiting']['count']);
        $this->assertNull($r['by']['waiting']['required']);
        // A channel with no credentials asks for them; it is never drawn as working.
        $this->assertSame('blocked', $r['by']['whatsapp']['tone']);
        $this->assertSame('connect', $r['by']['whatsapp']['required']['code']);
        $this->assertGreaterThanOrEqual(1, $r['all']['attention']);
    }

    public function test_waiting_is_the_length_of_the_inbox_list_it_opens(): void
    {
        $this->conversation($this->a, MessageDirection::Inbound);
        $this->conversation($this->a, MessageDirection::Inbound, [], 'mock', null, now()->subDays(2)->toDateTimeString());
        $this->conversation($this->a, MessageDirection::Outbound);

        $card = $this->cards($this->a)['by']['waiting'];
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?awaiting=1&per_page=50')->assertOk()->json('data');

        $this->assertSame(2, $card['count']);
        $this->assertCount($card['count'], $list);
        // The oldest of them has waited two days: late, not merely waiting.
        $this->assertSame('blocked', $card['tone']);
        $this->assertGreaterThanOrEqual(2 * 24 * 60 - 5, $card['happened']['minutes']);
        $this->assertSame('/inbox?show=awaiting', $card['to']);
    }

    public function test_unassigned_counts_open_conversations_with_no_owner(): void
    {
        $this->conversation($this->a, MessageDirection::Inbound);
        $this->conversation($this->a, MessageDirection::Inbound, ['assigned_to' => $this->a['admin']->id]);

        $by = $this->cards($this->a)['by'];
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?unassigned=1&per_page=50')->assertOk()->json('data');

        $this->assertSame(1, $by['unassigned']['count']);
        $this->assertCount(1, $list);
    }

    public function test_failed_counts_only_real_failures_in_the_last_week(): void
    {
        $this->conversation($this->a, MessageDirection::Outbound, [], 'whatsapp_cloud', MessageStatus::Failed);
        // A demo provider never meant to reach anyone: not a failure.
        $this->conversation($this->a, MessageDirection::Outbound, [], 'mock', MessageStatus::Failed);
        $this->conversation($this->a, MessageDirection::Outbound, [], 'whatsapp_cloud', MessageStatus::Failed, now()->subDays(9)->toDateTimeString());

        $card = $this->cards($this->a)['by']['failed'];

        $this->assertSame(1, $card['count']);
        $this->assertSame('blocked', $card['tone']);
    }

    public function test_a_draft_campaign_waits_for_an_audience_approval(): void
    {
        $this->draft($this->a, 'تجريبية');

        $card = $this->cards($this->a)['by']['campaigns'];

        $this->assertSame(1, $card['count']);
        $this->assertSame('approve_audience', $card['required']['code']);
    }

    public function test_another_workspaces_conversations_are_never_counted(): void
    {
        $this->conversation($this->b, MessageDirection::Inbound);
        $this->conversation($this->b, MessageDirection::Outbound, [], 'whatsapp_cloud', MessageStatus::Failed);
        $this->draft($this->b, 'خارجية');

        $by = $this->cards($this->a)['by'];

        $this->assertSame(0, $by['waiting']['count']);
        $this->assertSame(0, $by['failed']['count']);
        $this->assertSame(0, $by['campaigns']['count']);
        $this->assertSame(1, $this->cards($this->b)['by']['waiting']['count']);
    }

    public function test_a_rep_sees_only_their_own_cards_and_only_their_conversations(): void
    {
        $this->conversation($this->a, MessageDirection::Inbound);
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->conversation($this->a, MessageDirection::Inbound, ['assigned_to' => $rep->id]);

        $data = $this->actingAs($rep)->getJson('/api/v1/communications/centre')->assertOk()->json('data');
        $by = collect($data['cards'])->keyBy('key');

        $this->assertSame(1, $by['waiting']['count']);
        // Management cards are not shown to a rep, not shown empty.
        foreach (['unassigned', 'approvals', 'campaigns', 'reviews', 'placing'] as $key) {
            $this->assertArrayNotHasKey($key, $by->all());
        }
    }
}
