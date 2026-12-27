<?php

namespace Tests\Feature;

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
}
