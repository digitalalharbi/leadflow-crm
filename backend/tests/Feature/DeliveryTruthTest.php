<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A chip says only what the provider told us: an email written down by the log provider is not «sent», and an email
 * never claims «delivered» (it has no receipt), while a bounce counts as one. Another workspace's messages change nothing.
 */
class DeliveryTruthTest extends TestCase
{
    use RefreshDatabase;

    private function mail(array $t, array $attributes): void
    {
        $this->asTenant($t['tenant'], function () use ($t, $attributes) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'email' => 'c'.self::uniqueDigits(6).'@customer.test', 'status' => 'contacted', 'assigned_to' => $t['admin']->id]);
            LeadMessage::create($attributes + ['lead_id' => $lead->id, 'direction' => 'outbound', 'channel' => 'email', 'provider' => 'smtp', 'message_type' => 'text', 'body' => 'x', 'status' => 'sent', 'sent_at' => now()]);
        });
    }

    public function test_the_email_board_counts_real_sends_and_bounces_only_and_never_claims_delivery(): void
    {
        $a = $this->provisionTenant('Truth A');
        $b = $this->provisionTenant('Truth B');

        $this->mail($a, []);
        $this->mail($a, []);
        $this->mail($a, ['provider' => 'log']);   // written down, never handed to anybody
        $this->mail($a, ['status' => 'failed', 'sent_at' => null, 'failed_at' => now(), 'failure_code' => 'bounced', 'failure_reason' => 'mailbox unavailable']);
        $this->mail($b, []);

        $board = $this->actingAs($a['admin'])->getJson('/api/v1/messaging/delivery?days=7')->assertOk()->json('data.channels.email');

        $this->assertSame(3, $board['total'], 'the log provider is counted apart');
        $this->assertSame(1, $board['simulated']);
        $this->assertSame(2, $board['sent']);
        $this->assertSame(1, $board['bounced']);
        $this->assertSame(1, $board['failed']);
        $this->assertNull($board['delivered'], 'email has no delivery receipt: a dash, never a number');
    }
}
