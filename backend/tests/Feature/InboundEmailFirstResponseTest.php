<?php

namespace Tests\Feature;

use App\Domain\Mail\InboundEmailRecorder;
use App\Events\LeadReplied;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A customer's email that matches a lead is a response, like a WhatsApp reply: the first one stamps `first_response_at`
 * (and the first contact), once, and the second changes neither.
 *
 * Tenant isolation: `test_another_workspaces_lead_is_not_touched` proves a reply recorded in workspace A leaves workspace B's lead alone.
 */
class InboundEmailFirstResponseTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        // The reply event has its own tests; here only the lead's clocks are under test.
        Event::fake([LeadReplied::class]);
        $this->a = $this->provisionTenant('Reply A');
        $this->b = $this->provisionTenant('Reply B');
    }

    private function lead(array $t): Lead
    {
        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'email' => 'c'.self::uniqueDigits(5).'@customer.test', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new']));
    }

    private function record(array $t, Lead $lead, string $id): string
    {
        return $this->asTenant($t['tenant'], fn () => app(InboundEmailRecorder::class)->record($lead->fresh(), 'email_inbound', $id, 'Re: عرض', 'مهتم'));
    }

    public function test_the_first_email_reply_stamps_the_response_once(): void
    {
        $lead = $this->lead($this->a);
        $this->assertNull($lead->first_response_at);

        $this->assertSame('recorded', $this->record($this->a, $lead, 'm1'));
        $first = $this->asTenant($this->a['tenant'], fn () => $lead->fresh());
        $this->assertNotNull($first->first_response_at);
        $this->assertNotNull($first->first_contact_at);

        $this->travel(2)->hours();
        $this->record($this->a, $lead, 'm2');
        $again = $this->asTenant($this->a['tenant'], fn () => $lead->fresh());
        $this->assertEquals($first->first_response_at, $again->first_response_at);
    }

    public function test_another_workspaces_lead_is_not_touched(): void
    {
        $mine = $this->lead($this->a);
        $theirs = $this->lead($this->b);

        $this->record($this->a, $mine, 'm1');

        $this->assertNull($this->asTenant($this->b['tenant'], fn () => $theirs->fresh()->first_response_at));
    }
}
