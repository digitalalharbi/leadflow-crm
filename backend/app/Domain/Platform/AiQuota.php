<?php

namespace App\Domain\Platform;

use App\Models\AiUsage;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Who may use the platform's AI key, and how much.
 *
 * Closed by default. The key serves a workspace only when the owner has turned the service on, the workspace's plan has
 * a quota above zero, the workspace has not used it up this month, and the platform's own monthly ceiling is not
 * reached. Counts are kept per workspace and month; no prompt or answer is stored.
 */
final class AiQuota
{
    public const CLOSED = 'platform_closed';

    public const NO_PLAN_QUOTA = 'plan_no_quota';

    public const PLAN_REACHED = 'plan_quota_reached';

    public const PLATFORM_REACHED = 'platform_cap_reached';

    /** @return string|null why the platform key may not be used now, or null when it may */
    public function refusal(?Tenant $tenant): ?string
    {
        if ($tenant === null || ! filled(config('services.anthropic.key')) || config('services.anthropic.enabled') !== true) {
            return self::CLOSED;
        }

        $limit = $this->limit($tenant);

        if ($limit <= 0) {
            return self::NO_PLAN_QUOTA;
        }

        if ($this->used($tenant) >= $limit) {
            return self::PLAN_REACHED;
        }

        $cap = (int) config('services.anthropic.monthly_call_cap');

        return $cap > 0 && $this->platformCalls() >= $cap ? self::PLATFORM_REACHED : null;
    }

    /**
     * Where the platform's AI service stands, from what the console holds: `missing` (no key), `closed` (a key, but the owner has
     * not opened the service) or `open`. A key found in the server environment alone never opens it.
     *
     * @return 'missing'|'closed'|'open'
     */
    public function serviceState(): string
    {
        return match (true) {
            ! filled(config('services.anthropic.key')) => 'missing',
            config('services.anthropic.enabled') !== true => 'closed',
            default => 'open',
        };
    }

    /** Whether the service is open to this workspace's plan: a quota above zero. A used-up month is still open, only spent. */
    public function openFor(?Tenant $tenant): bool
    {
        return $tenant !== null && $this->serviceState() === 'open' && $this->limit($tenant) > 0;
    }

    /** Calls this month the workspace's plan allows; 0 when the plan is not listed. */
    public function limit(Tenant $tenant): int
    {
        $quotas = json_decode((string) config('services.anthropic.plan_quotas'), true);
        $plan = $tenant->subscriptionPlan?->key ?? $tenant->plan;

        return is_array($quotas) && $plan !== null ? max(0, (int) ($quotas[$plan] ?? 0)) : 0;
    }

    public function used(Tenant $tenant): int
    {
        return (int) AiUsage::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('month', now()->format('Y-m'))->value('calls');
    }

    public function platformCalls(): int
    {
        return (int) AiUsage::withoutGlobalScopes()->where('month', now()->format('Y-m'))->sum('calls');
    }

    /** One call served to the workspace. Atomic, so two workers never lose a count. */
    public function record(Tenant $tenant, int $input = 0, int $output = 0): void
    {
        $month = now()->format('Y-m');

        DB::statement(
            'INSERT INTO ai_usage (tenant_id, month, calls, input_tokens, output_tokens, created_at, updated_at) VALUES (?, ?, 1, ?, ?, NOW(), NOW())
             ON CONFLICT (tenant_id, month) DO UPDATE SET calls = ai_usage.calls + 1, input_tokens = ai_usage.input_tokens + EXCLUDED.input_tokens,
             output_tokens = ai_usage.output_tokens + EXCLUDED.output_tokens, updated_at = NOW()',
            [$tenant->id, $month, max(0, $input), max(0, $output)],
        );
    }

    /** What this workspace sees: its own numbers and the word for why, never anything of the platform's. @return array<string,mixed> */
    public function forWorkspace(?Tenant $tenant): array
    {
        if ($tenant === null) {
            return ['limit' => null, 'used' => null, 'reason' => self::CLOSED];
        }

        $refusal = $this->refusal($tenant);

        return ['limit' => $this->limit($tenant) ?: null, 'used' => $this->used($tenant), 'reason' => $refusal];
    }

    /** The console's view: this month, all workspaces together, counts only. @return array{calls:int,workspaces:int,input_tokens:int,output_tokens:int} */
    public function platformUsage(): array
    {
        $rows = AiUsage::withoutGlobalScopes()->where('month', now()->format('Y-m'));

        return [
            'calls' => (int) (clone $rows)->sum('calls'),
            'workspaces' => (clone $rows)->where('calls', '>', 0)->count(),
            'input_tokens' => (int) (clone $rows)->sum('input_tokens'),
            'output_tokens' => (int) (clone $rows)->sum('output_tokens'),
        ];
    }
}
