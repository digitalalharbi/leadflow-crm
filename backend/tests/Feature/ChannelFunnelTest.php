<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The channel funnel: accepted, delivered, read, answered. Fake rows only; nothing here reaches a person.
 * Tenant isolation: `test_another_workspaces_messages_are_never_counted` proves workspace A never sees workspace B's numbers.
 */
class ChannelFunnelTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Funnel A');
        $this->b = $this->provisionTenant('Funnel B');
    }

    private function send(array $t, MessageStatus $status, string $channel = 'whatsapp', bool $reply = false, array $extra = [], string $provider = 'meta_cloud'): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($status, $channel, $reply, $extra, $provider) {
            $lead = Lead::create([
                'full_name' => 'عميل تجريبي', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New,
            ]);
            $out = LeadMessage::create($extra + [
                'lead_id' => $lead->id, 'direction' => MessageDirection::Outbound, 'channel' => MessageChannel::from($channel), 'provider' => $provider,
                'message_type' => 'text', 'body' => 'نص', 'status' => $status,
            ]);
            $out->forceFill(['created_at' => now()->subHour()])->saveQuietly();
            if ($reply) {
                LeadMessage::create([
                    'lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::from($channel), 'provider' => $provider,
                    'message_type' => 'text', 'body' => 'رد', 'status' => MessageStatus::Received,
                ]);
            }

            return $lead;
        });
    }

    private function funnel(array $t, string $channel = 'whatsapp'): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/communications/funnel?channel='.$channel)->assertOk()->json('data');
    }

    public function test_stages_count_what_each_receipt_reported(): void
    {
        $this->send($this->a, MessageStatus::Sent);
        $this->send($this->a, MessageStatus::Delivered);
        $this->send($this->a, MessageStatus::Read, reply: true);
        $this->send($this->a, MessageStatus::Failed);

        $d = $this->funnel($this->a);

        $this->assertSame(3, $d['stages']['accepted']);
        $this->assertSame(2, $d['stages']['delivered']);
        $this->assertSame(1, $d['stages']['read']);
        $this->assertSame(1, $d['stages']['answered']);
        $this->assertSame(1, $d['failed']);
    }

    public function test_a_provider_that_never_reports_receipts_leaves_delivered_and_read_unknown(): void
    {
        $this->send($this->a, MessageStatus::Sent);
        $this->send($this->a, MessageStatus::Sent);

        $d = $this->funnel($this->a);

        $this->assertSame(2, $d['stages']['accepted']);
        $this->assertNull($d['stages']['delivered']);
        $this->assertNull($d['stages']['read']);
    }

    public function test_a_pending_message_with_an_unknown_outcome_is_counted_apart(): void
    {
        $this->send($this->a, MessageStatus::Pending, extra: ['unknown_outcome_at' => now()->subMinutes(5)]);

        $d = $this->funnel($this->a);

        $this->assertSame(1, $d['unknown']);
        $this->assertSame(0, $d['stages']['accepted']);
        $this->assertSame(0, $d['failed']);
    }

    public function test_demo_providers_and_other_channels_are_left_out(): void
    {
        $this->send($this->a, MessageStatus::Sent, provider: 'mock');
        $this->send($this->a, MessageStatus::Sent, channel: 'email', provider: 'smtp');

        $this->assertSame(0, $this->funnel($this->a)['total']);
        $this->assertSame(1, $this->funnel($this->a, 'email')['total']);
    }

    public function test_another_workspaces_messages_are_never_counted(): void
    {
        $this->send($this->b, MessageStatus::Delivered, reply: true);
        $this->send($this->b, MessageStatus::Delivered);

        $this->assertSame(0, $this->funnel($this->a)['total']);
        $this->assertSame(2, $this->funnel($this->b)['total']);
    }

    public function test_the_channel_must_be_one_of_the_two(): void
    {
        $this->actingAs($this->a['admin'])->getJson('/api/v1/communications/funnel?channel=sms')->assertStatus(422);
    }
}
