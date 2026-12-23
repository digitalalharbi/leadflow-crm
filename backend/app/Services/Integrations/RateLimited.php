<?php

namespace App\Services\Integrations;

use RuntimeException;

/** A platform said "slow down" (HTTP 429). Carries how long it asked us to wait, when it said. */
class RateLimited extends RuntimeException
{
    public function __construct(string $label, public readonly int $retryAfterSeconds = 0)
    {
        parent::__construct($label.' error: 429');
    }
}
