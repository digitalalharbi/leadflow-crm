<?php

namespace App\Domain\Platform;

use App\Models\Integration;
use App\Services\Whatsapp\WhatsappProviderRegistry;
use App\Support\TenantContext;

/**
 * Where the shared WSLA provider stands, for the platform owner's console and the readiness list.
 *
 * It answers with words, never with a value that could be a secret: the address WSLA is reached at, the limits, the
 * capability matrix the registry already holds, who may enter a token, and how many workspaces are connected and in
 * what state. A workspace's token, number and webhook address are never read into the answer.
 *
 * The status words are honest: nothing here says WSLA is working. `READY_TO_CONNECT` means the owner recorded that
 * WSLA approved the platform's use, so a workspace may connect; whether a message really travels is only proven by a
 * real round trip, which a workspace row carries, not this one.
 */
class WslaPlatformStatus
{
    /** The most workspaces named in the answer; the counts always cover all of them. */
    private const LIST_LIMIT = 8;

    public function __construct(private WhatsappProviderRegistry $registry, private TenantContext $context) {}

    /** AWAITING_CREDENTIALS until the owner records that WSLA's account exists, then the provider's own review decides. */
    public function state(): string
    {
        return match ((string) config('services.wsla.review_status')) {
            'approved' => 'READY_TO_CONNECT',
            'submitted' => 'AWAITING_PROVIDER_APPROVAL',
            default => 'AWAITING_CREDENTIALS',
        };
    }

    /** @return array<string,mixed> */
    public function describe(): array
    {
        $perLead = config('services.wsla.messages_per_lead_per_minute');

        return [
            'status' => $this->state(),
            'review' => config('services.wsla.review_status') ?: null,
            'base_url' => (string) config('services.wsla.base_url'),
            'token_policy' => config('services.wsla.token_policy') === 'locked' ? 'locked' : 'admin',
            'limits' => [
                'timeout_seconds' => (int) config('services.wsla.timeout'),
                'per_lead_per_minute' => $perLead !== null ? (int) $perLead : (int) config('integrations.whatsapp.messages_per_lead_per_minute'),
                'per_lead_per_minute_from_console' => $perLead !== null,
            ],
            // The registry's own matrix: yes, no or conditional, never assumed.
            'capabilities' => $this->registry->capabilities(WhatsappProviderRegistry::WSLA),
            'workspaces' => $this->workspaces(),
        ];
    }

    /** @return array{total:int,connected:int,error:int,idle:int,workspaces:list<array{name:string,state:string}>} */
    private function workspaces(): array
    {
        $rows = $this->context->withoutScope(fn () => Integration::query()
            ->where('provider', 'whatsapp')
            ->with('tenant:id,name')
            ->get()
            ->filter(fn (Integration $i) => ($i->config['provider'] ?? null) === 'wsla')
            ->map(fn (Integration $i) => [
                'name' => (string) ($i->tenant?->name ?? ''),
                'state' => match (true) {
                    $i->status === Integration::ERROR => 'error',
                    $i->is_active && filled(($i->credentials ?? [])['wsla_token'] ?? null) => 'connected',
                    default => 'idle',
                },
            ])->values()->all());

        $counts = array_count_values(array_column($rows, 'state'));
        $rank = ['error' => 0, 'idle' => 1, 'connected' => 2];
        usort($rows, fn ($a, $b) => [$rank[$a['state']], $a['name']] <=> [$rank[$b['state']], $b['name']]);

        return [
            'total' => count($rows),
            'connected' => $counts['connected'] ?? 0,
            'error' => $counts['error'] ?? 0,
            'idle' => $counts['idle'] ?? 0,
            'workspaces' => array_slice($rows, 0, self::LIST_LIMIT),
        ];
    }
}
