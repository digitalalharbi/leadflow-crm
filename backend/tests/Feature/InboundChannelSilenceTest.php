<?php

namespace Tests\Feature;

use App\Domain\Integrations\SyncHealthBoard;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What customers write in on WhatsApp and email goes quiet like any source: the owner's number, then its own rate; two workspaces. */
class InboundChannelSilenceTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Inbound Alpha');
        $this->b = $this->provisionTenant('Inbound Beta');
    }

    private function inbound(array $t, string $channel, $at): void
    {
        $this->asTenant($t['tenant'], function () use ($channel, $at) {
            $lead = Lead::create(['full_name' => 'عميل تجريبي', 'phone_normalized' => '+9665000'.random_int(10000, 99999), 'status' => 'new']);
            $m = LeadMessage::create(['lead_id' => $lead->id, 'direction' => 'inbound', 'channel' => $channel, 'body' => 'نص', 'status' => 'received']);
            $m->forceFill(['created_at' => $at])->save();
        });
    }

    private function board(array $t): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data');
    }

    private function channel(array $board, string $key): array
    {
        return collect($board['channels'])->firstWhere('provider', $key);
    }

    public function test_a_channel_that_never_received_anything_is_not_silent_and_not_a_source(): void
    {
        $row = $this->channel($this->board($this->a), 'whatsapp');

        $this->assertSame('never', $row['delivery']['status']);
        $this->assertFalse($row['active']);
        $this->assertSame(72, $row['delivery']['silent_after_hours']);
    }

    public function test_a_quiet_channel_is_silent_by_default_and_by_the_owners_number_and_never_by_another_workspace(): void
    {
        $this->inbound($this->a, 'whatsapp', now()->subDays(5));
        $this->inbound($this->a, 'email', now()->subHour());
        $this->inbound($this->b, 'whatsapp', now()->subMinute());

        $board = $this->board($this->a);
        $this->assertSame('silent', $this->channel($board, 'whatsapp')['delivery']['status'], 'five days against the 72-hour default');
        $this->assertSame('ok', $this->channel($board, 'email')['delivery']['status']);
        $this->assertSame('ok', $this->channel($this->board($this->b), 'whatsapp')['delivery']['status'], 'the other workspace is not made silent by A');

        $this->actingAs($this->a['admin'])->patchJson('/api/v1/settings', ['whatsapp_silent_after_hours' => 240])->assertOk();
        app('auth')->forgetGuards();

        $row = $this->channel($this->board($this->a), 'whatsapp');
        $this->assertSame(240, $row['delivery']['silent_after_hours']);
        $this->assertSame('ok', $row['delivery']['status'], 'the owner widened it');
        $this->assertNull($this->channel($this->board($this->b), 'whatsapp')['delivery']['reason'], 'and only for their own workspace');
    }

    public function test_the_silent_number_on_the_home_check_equals_the_length_of_its_list(): void
    {
        $this->inbound($this->a, 'whatsapp', now()->subDays(6));
        $this->inbound($this->a, 'email', now()->subDays(20));

        $board = $this->board($this->a);
        $silent = collect($board['sources'])->concat($board['channels'])->where('active', true)->filter(fn ($s) => SyncHealthBoard::isSilent($s));

        $lag = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality')->assertOk()->json('data.checks'))->firstWhere('key', 'event_lag');
        $this->assertSame(2, $silent->count());
        $this->assertSame($silent->count(), $lag['count']);
        $this->assertCount($lag['count'], collect($lag['breakdown']), 'the card number opens a list of the same length');
    }
}
