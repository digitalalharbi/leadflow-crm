<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * "Now" as the database should read it, in UTC, for the few raw SQL fragments that compare a column with the present.
 *
 * Production: the database's own clock, exactly as before. A test that froze the application clock
 * (`Carbon::setTestNow`) gets that same instant as a literal, so the rows the test wrote with `now()` and the
 * filters that read them agree on what time it is. Without this, a frozen clock and PostgreSQL's real `now()`
 * disagree, and a test that passes at noon fails at midnight (or the other way round) for no product reason.
 */
final class SqlClock
{
    public static function nowUtc(): string
    {
        if (! Carbon::hasTestNow()) {
            return "(now() at time zone 'UTC')";
        }

        return "('".Carbon::now()->utc()->format('Y-m-d H:i:s.u')."'::timestamp)";
    }
}
