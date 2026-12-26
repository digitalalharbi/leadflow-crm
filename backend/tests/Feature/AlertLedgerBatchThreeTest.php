<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertLedger;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Sla\SlaSweeper;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Batch three: a customer's reply and a message awaiting approval are open until somebody acts. Test recipients only. */
class AlertLedgerBatchThreeTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Ledger Three Co');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function told(?array $t = null): int
    {
        return DB::table('notifications')->where('notifiable_id', ($t ?? $this->t)['admin']->id)->count();
    }

    private function lead(?array $t = null): Lead
    {
        $t ??= $this->t;

        return $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'عميل تجريبي', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new']));
    }

    private function message(Lead $lead, string $direction): void
    {
        $this->asTenant($this->t['tenant'], fn () => LeadMessage::create(['lead_id' => $lead->id, 'direction' => $direction, 'channel' => 'whatsapp', 'body' => 'نص', 'status' => $direction === 'inbound' ? 'received' : 'sent']));
    }

    public function test_an_unanswered_reply_is_said_once_more_and_an_answered_one_closes(): void
    {
        $waiting = $this->lead();
        $answered = $this->lead();

        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->message($waiting, 'inbound');
        $this->message($answered, 'inbound');
        $this->asTenant($this->t['tenant'], function () use ($waiting, $answered) {
            ImportantAlerts::customerReplied($waiting, 'whatsapp');
            ImportantAlerts::customerReplied($answered, 'whatsapp');
            $this->assertTrue(AlertLedger::isOpen("reply:{$waiting->id}"));
        });
        $this->message($answered, 'outbound');

        $before = $this->told();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->assertSame(['closed' => 1, 'escalated' => 0], app(SlaSweeper::class)->followThrough($this->t['tenant']), 'inside two hours only the answered one closes');

        Carbon::setTestNow('2026-12-01 10:30:00');
        $this->assertSame(1, app(SlaSweeper::class)->followThrough($this->t['tenant'])['escalated']);
        $this->assertGreaterThan($before, $this->told());
        $this->assertSame(0, app(SlaSweeper::class)->followThrough($this->t['tenant'])['escalated'], 'once per episode');
    }

    public function test_a_message_awaiting_approval_closes_when_it_is_decided(): void
    {
        $lead = $this->lead();
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            ImportantAlerts::messageNeedsApproval($lead, 'whatsapp', 'مساعد');
            $this->assertTrue(AlertLedger::isOpen("approval:{$lead->id}:whatsapp"));
        });

        // Nothing awaits a decision for this lead (the proposal row is absent), so the episode is over.
        $this->assertSame(1, app(SlaSweeper::class)->followThrough($this->t['tenant'])['closed']);
        $this->asTenant($this->t['tenant'], fn () => $this->assertFalse(AlertLedger::isOpen("approval:{$lead->id}:whatsapp")));
    }

    public function test_one_workspaces_open_replies_never_escalate_in_another(): void
    {
        $other = $this->provisionTenant('Ledger Three Other');
        $lead = $this->lead();
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->message($lead, 'inbound');
        $this->asTenant($this->t['tenant'], fn () => ImportantAlerts::customerReplied($lead, 'whatsapp'));

        Carbon::setTestNow('2026-12-02 08:00:00');
        $before = $this->told($other);
        $this->assertSame(['closed' => 0, 'escalated' => 0], app(SlaSweeper::class)->followThrough($other['tenant']));
        $this->assertSame($before, $this->told($other));
        $this->asTenant($this->t['tenant'], fn () => $this->assertTrue(AlertLedger::isOpen("reply:{$lead->id}")));
    }
}
