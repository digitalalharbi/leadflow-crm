<?php

namespace App\Support;

/**
 * Keeps a test from reaching a real customer.
 *
 * Every door that leaves the process by something other than Laravel's HTTP client (an SMTP login, an AWS call)
 * asks here first. Under the `testing` environment the answer is always no: tests use the fake mailer, the mock
 * WhatsApp provider, or `Http::fake`, and a test that wanted to send for real would have to change this on purpose,
 * where a reviewer can see it. The HTTP-based providers are covered by `Http::preventStrayRequests()` in the test
 * case's setUp, which turns any request nobody faked into an exception instead of a network call.
 */
final class OutboundGuard
{
    /** A reason to refuse, or null when sending is allowed here. */
    public static function refusal(string $door): ?string
    {
        return app()->environment('testing')
            ? "Blocked: a test may never send through a real {$door} connection. Use the fake mailer, the mock WhatsApp provider or Http::fake."
            : null;
    }
}
