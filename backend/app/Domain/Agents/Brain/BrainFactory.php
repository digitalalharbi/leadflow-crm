<?php

namespace App\Domain\Agents\Brain;

use App\Domain\Platform\AiQuota;
use App\Support\TenantContext;

/**
 * The model behind the agents. The platform's key, within the workspace plan's quota; a key a workspace saved before
 * this existed keeps working until it is removed (nobody can add one now); otherwise blocked, with the reason.
 */
class BrainFactory
{
    public function __construct(private TenantContext $context, private AiQuota $quota) {}

    public function make(): AgentBrain
    {
        $tenant = $this->context->get();
        $own = $tenant?->settings?->ai_api_key;

        if (filled($own)) {
            return new GuardedBrain(new ClaudeBrain((string) $own));
        }

        if (($why = $this->quota->refusal($tenant)) !== null) {
            return new BlockedBrain($why === AiQuota::CLOSED && ! filled(config('services.anthropic.key')) ? 'no_api_key' : $why);
        }

        return new GuardedBrain(new MeteredBrain(new ClaudeBrain((string) config('services.anthropic.key')), $tenant, $this->quota));
    }
}
