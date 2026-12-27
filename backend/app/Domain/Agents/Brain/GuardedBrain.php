<?php

namespace App\Domain\Agents\Brain;

use App\Domain\Agents\ModelPayloadGuard;
use App\Domain\Agents\ModelPayloadRefused;

/**
 * Every brain the product builds is this one on the outside: what it is about to send passes
 * {@see ModelPayloadGuard::outgoing()} first, so no path, old or added later, can hand an outside model a money field,
 * a phone or an email. A refusal is a thrown {@see ModelPayloadRefused}; the callers already answer from their rules
 * when a model turn fails.
 */
final class GuardedBrain implements AgentBrain
{
    public function __construct(private AgentBrain $inner) {}

    public function status(): array
    {
        return $this->inner->status();
    }

    public function think(string $agent, array $system, array $messages, array $tools): BrainReply
    {
        [$system, $messages] = ModelPayloadGuard::outgoing($system, $messages);

        return $this->inner->think($agent, $system, $messages, $tools);
    }
}
