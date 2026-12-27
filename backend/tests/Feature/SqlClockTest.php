<?php

namespace Tests\Feature;

use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\PipelineOverview;
use App\Support\SqlClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SqlClockTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_database_reads_the_same_instant_as_a_frozen_application_clock(): void
    {
        Carbon::setTestNow('2026-12-27 20:57:30');

        $read = DB::selectOne('select '.SqlClock::nowUtc().'::timestamp as n')->n;

        $this->assertSame('2026-12-27 20:57:30', substr((string) $read, 0, 19));
    }

    public function test_without_a_frozen_clock_it_is_the_databases_own_clock(): void
    {
        Carbon::setTestNow();

        $this->assertSame("(now() at time zone 'UTC')", SqlClock::nowUtc());
    }

    public function test_the_lead_counter_rules_are_the_same_sql_as_before_when_no_clock_is_frozen(): void
    {
        Carbon::setTestNow();
        $old = "(now() at time zone 'UTC')";

        $rules = LeadCounters::sql('Asia/Riyadh');
        $this->assertNotEmpty($rules);
        foreach ($rules as $key => $sql) {
            $this->assertStringNotContainsString('::timestamp', $sql, "{$key} must not carry a literal clock outside a test");
        }
        $this->assertStringContainsString($old, implode(' ', $rules), 'the open-ended rules still read the database clock');
        $this->assertStringContainsString($old, PipelineOverview::stalledSql(3));

        // Frozen, every place that read the database clock reads the frozen instant instead, and nowhere else changes
        // meaning: the same number of clock reads per rule (other fragments, such as the start of today, come from PHP's clock).
        Carbon::setTestNow('2026-12-27 20:57:30');
        $literal = SqlClock::nowUtc();
        foreach (LeadCounters::sql('Asia/Riyadh') as $key => $sql) {
            $this->assertSame(substr_count($rules[$key], $old), substr_count($sql, $literal), "{$key} reads the clock a different number of times");
            $this->assertStringNotContainsString($old, $sql, "{$key} still reads the database clock under a frozen test clock");
        }
        Carbon::setTestNow();
    }
}
