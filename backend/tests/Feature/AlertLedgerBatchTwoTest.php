<?php

namespace Tests\Feature;

use App\Domain\Notifications\AlertLedger;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Sla\SlaSweeper;
use App\Models\Anomaly;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Batch two: hot leads, tracking failures and spend anomalies know when they end. Test recipients only. */
class AlertLedgerBatchTwoTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Ledger Two Co');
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

    public function test_tracking_failure_is_told_once_a_day_and_its_return_is_news_after_recovery(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->asTenant($this->t['tenant'], function () {
            ImportantAlerts::trackingFailure('meta', 'meta', 'لم يصل أي حدث');
            $one = $this->told();
            $this->assertGreaterThan(0, $one);
            ImportantAlerts::trackingFailure('meta', 'meta', 'لم يصل أي حدث');
            $this->assertSame($one, $this->told(), 'quiet inside the day');

            $this->assertTrue(ImportantAlerts::trackingRecovered('meta'));
            ImportantAlerts::trackingFailure('meta', 'meta', 'لم يصل أي حدث');
            $this->assertGreaterThan($one, $this->told(), 'it came back: told at once');
        });
    }

    public function test_an_anomaly_closes_when_it_stops_showing_up(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->asTenant($this->t['tenant'], function () {
            ImportantAlerts::budgetAnomaly('spend_spike:meta', 'قفزة', 'نص');
            $this->assertTrue(AlertLedger::isOpen('budget_anomaly:spend_spike:meta'));
            Anomaly::create(['kind' => 'spend_spike', 'subject' => 'meta', 'detected_on' => '2026-12-01', 'severity' => 'warning', 'observed' => 2, 'expected' => 1, 'context' => []]);

            Carbon::setTestNow('2026-12-02 08:00:00');
            $this->assertSame(0, ImportantAlerts::closeQuietAnomalies(), 'seen yesterday: still open');
            Carbon::setTestNow('2026-12-04 08:00:00');
            $this->assertSame(1, ImportantAlerts::closeQuietAnomalies());
            $this->assertFalse(AlertLedger::isOpen('budget_anomaly:spend_spike:meta'));
        });
    }

    public function test_a_hot_lead_nobody_reached_is_said_once_more_to_the_managers_and_a_cooled_one_closes(): void
    {
        $hot = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل ساخن', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'temperature' => 'hot']));
        $cooled = $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'عميل بارد', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'temperature' => 'hot']));

        Carbon::setTestNow('2026-12-01 08:00:00');
        $this->asTenant($this->t['tenant'], function () use ($hot, $cooled) {
            ImportantAlerts::hotLead($hot);
            ImportantAlerts::hotLead($cooled);
            $told = $this->told();
            ImportantAlerts::hotLead($hot);
            $this->assertSame($told, $this->told(), 'told once');
        });
        Lead::withoutGlobalScopes()->whereKey($cooled->id)->update(['temperature' => 'warm']);

        $before = $this->told();
        Carbon::setTestNow('2026-12-01 10:30:00');
        $out = app(SlaSweeper::class)->followThrough($this->t['tenant']);
        $this->assertSame(1, $out['escalated']);
        $this->assertSame(1, $out['closed']);
        $this->assertGreaterThan($before, $this->told());
    }

    public function test_one_workspaces_open_alerts_never_close_or_escalate_in_another(): void
    {
        $other = $this->provisionTenant('Ledger Two Other');
        $this->asTenant($this->t['tenant'], fn () => ImportantAlerts::trackingFailure('meta', 'meta', 'عطل'));

        $this->asTenant($other['tenant'], function () {
            $this->assertFalse(ImportantAlerts::trackingRecovered('meta'));
            $this->assertSame(0, ImportantAlerts::closeQuietAnomalies());
        });
        $this->assertSame(0, $this->told($other));
        $this->asTenant($this->t['tenant'], fn () => $this->assertTrue(AlertLedger::isOpen('tracking:meta')));
    }
}
