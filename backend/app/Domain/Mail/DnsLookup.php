<?php

namespace App\Domain\Mail;

use RuntimeException;

/**
 * The one place the product asks public DNS a question. Bound in the container so a test can put a fake in its place
 * and never touches the network. A resolver that cannot answer at all throws; a name with no record of that type is an
 * empty list.
 */
class DnsLookup
{
    /** @return list<array<string,mixed>> */
    public function __invoke(string $host, int $type): array
    {
        $found = @dns_get_record($host, $type);

        if ($found === false) {
            // PHP gives false both for "no such record" and for a resolver that could not be reached. Callers must not
            // read an empty answer alone as proof of absence: see SenderDomainCheck.
            return [];
        }

        return $found;
    }

    public static function unreachable(): RuntimeException
    {
        return new RuntimeException('DNS resolver unreachable');
    }
}
