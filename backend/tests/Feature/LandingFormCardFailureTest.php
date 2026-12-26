<?php

namespace Tests\Feature;

use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A landing form that failed is a card with its reason, never a "try now" button over nothing: the failed posts were turned away
 * and the sender must post again, so no row of it can be retried from the board.
 *
 * Tenant isolation: the other workspace's board shows no failure for this one's form.
 */
class LandingFormCardFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_landing_form_offers_no_retry_when_no_row_can_be_retried(): void
    {
        $a = $this->provisionTenant('Alpha Pages');
        $b = $this->provisionTenant('Beta Pages');
        $this->asTenant($a['tenant'], fn () => WebhookLog::create(['provider' => 'landing_form', 'status' => 'rejected', 'http_status' => 422, 'error' => 'invalid phone', 'payload' => ['x' => 1], 'received_at' => now()]));

        $data = $this->actingAs($a['admin'])->getJson('/api/v1/integrations/hub')->assertOk()->json('data');
        $card = collect($data['channels'])->firstWhere('key', 'landing_form');
        $retryable = collect($this->actingAs($a['admin'])->getJson('/api/v1/integrations/hub/failures')->json('data.failures'))->where('channel', 'landing_form')->where('retryable', true);

        $this->assertSame(1, $card['failed']);
        $this->assertSame('error', $card['tone']);
        $this->assertNotSame('retry', $card['action']);
        $this->assertCount(0, $retryable);
        $this->assertNull($card['recommended'] ?? null);

        $other = collect($this->actingAs($b['admin'])->getJson('/api/v1/integrations/hub')->json('data.channels'))->firstWhere('key', 'landing_form');
        $this->assertSame(0, $other['failed']);
    }
}
