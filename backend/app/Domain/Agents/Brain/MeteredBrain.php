<?php

namespace App\Domain\Agents\Brain;

use App\Domain\Platform\AiQuota;
use App\Models\Tenant;

/** The platform's key, counted: every answered turn is one call against the workspace's quota. */
final class MeteredBrain implements AgentBrain
{
    public function __construct(private AgentBrain $inner, private Tenant $tenant, private AiQuota $quota) {}

    public function status(): array
    {
        return $this->inner->status();
    }

    public function think(string $agent, array $system, array $messages, array $tools): BrainReply
    {
        // Checked again at every turn, so a long conversation stops at the quota instead of running past it.
        if (($why = $this->quota->refusal($this->tenant)) !== null) {
            return (new BlockedBrain($why))->think($agent, $system, $messages, $tools);
        }

        $reply = $this->inner->think($agent, $system, $messages, $tools);
        $this->quota->record($this->tenant, (int) ($reply->usage['input_tokens'] ?? 0), (int) ($reply->usage['output_tokens'] ?? 0));

        return $reply;
    }
}
