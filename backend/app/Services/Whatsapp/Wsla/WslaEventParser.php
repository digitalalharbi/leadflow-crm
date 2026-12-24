<?php

namespace App\Services\Whatsapp\Wsla;

/**
 * Turns one WSLA webhook body into normalized events. THE ONLY PLACE that may know WSLA's JSON.
 *
 * A parser is written from an authenticated sample WSLA support confirmed (see docs/WSLA.md), checked in as a fixture, and
 * proven by the contract test against that fixture. It must be pure: no database, no HTTP, no clock.
 *
 * Contract:
 *  - return `[]` when the body is not a shape this parser recognises with certainty (the registry then tries the next parser,
 *    and finally quarantines the delivery);
 *  - never guess a field: a body that is only partly understood returns `[]` or an event whose `isActionable()` is false;
 *  - a batch body returns one event per item.
 */
interface WslaEventParser
{
    /**
     * @param  array<string,mixed>  $payload  the decoded JSON body
     * @return list<NormalizedWslaEvent>
     */
    public function parse(array $payload): array;
}
