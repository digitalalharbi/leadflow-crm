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
 * The "we are late" chip: customers whose last message has waited longer than the centre's late limit. The chip's
 * number must equal the list it opens.
 * Tenant isolation: `test_another_workspaces_waits_are_not_counted` proves workspace A never counts workspace B's customers.
 */
class InboxLateChipTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Late A');
        $this->b = $this->provisionTenant('Late B');
    }

    private function customerWrote(array $t, int $hoursAgo): void
    {
        $this->asTenant($t['tenant'], function () use ($hoursAgo) {
            $lead = Lead::create([
                'full_name' => 'عميل تجريبي', 'phone' => '0551234567', 'phone_normalized' => '+9665'.self::uniqueDigits(8),
                'email' => self::uniqueDigits(6).'@customer.test', 'status' => LeadStatus::New,
            ]);
            $m = LeadMessage::create([
                'lead_id' => $lead->id, 'direction' => MessageDirection::Inbound, 'channel' => MessageChannel::Whatsapp, 'provider' => 'mock',
                'message_type' => 'text', 'body' => 'نص', 'status' => MessageStatus::Received,
            ]);
            $at = now()->subHours($hoursAgo);
            $m->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        });
    }

    public function test_the_late_chip_counts_exactly_what_its_list_shows(): void
    {
        $this->customerWrote($this->a, 30);
        $this->customerWrote($this->a, 26);
        $this->customerWrote($this->a, 2);

        $counts = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts')->assertOk()->json('data');
        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?late=1')->assertOk()->json('data');

        $this->assertSame(2, $counts['show']['late']);
        $this->assertSame(3, $counts['show']['awaiting']);
        $this->assertCount($counts['show']['late'], $list);
    }

    public function test_another_workspaces_waits_are_not_counted(): void
    {
        $this->customerWrote($this->b, 40);

        $this->assertSame(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox/counts')->json('data.show.late'));
        $this->assertCount(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/inbox?late=1')->json('data'));
    }
}
