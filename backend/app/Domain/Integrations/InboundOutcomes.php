<?php

namespace App\Domain\Integrations;

use App\Models\Integration;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * What became of the deliveries a push source received, kept apart by cause so the health board can say which one it is.
 *
 *  - `refused`   : the secret or signature did not hold (the platform is calling and being turned away);
 *  - `stale`     : a signed delivery whose timestamp is outside the window (a captured one replayed, or a clock far off);
 *  - `malformed` : proven sender, but a body nobody can read as a lead (empty, not JSON, no way to reach the person);
 *  - `failed`    : ours — the lead was fine and we could not process it, so the sender is told to retry;
 *  - `replay`    : the same signed delivery sent again inside its window, answered and not ingested twice;
 *  - `duplicate` : a person we already have, re-sent. Information, never a failure.
 *
 * Written on the workspace's own integration row, one write a minute per kind, so a flood of forged or broken calls
 * is never a flood of updates: `count` is therefore "logged events", not "calls". Nothing in here carries a body, a
 * secret or a name, and nothing is an input to a lead.
 */
class InboundOutcomes
{
    public const KINDS = ['refused', 'stale', 'malformed', 'failed', 'replay', 'duplicate'];

    /** The kinds that mean a delivery was NOT taken, as opposed to being taken twice. */
    public const REFUSALS = ['refused', 'stale', 'malformed', 'failed'];

    public function __construct(private readonly TenantContext $context) {}

    /** Counts one outcome on the integration; false when it was skipped (inside the minute, or no active workspace). */
    public static function note(?Integration $integration, string $kind): bool
    {
        if ($integration === null || ! in_array($kind, self::KINDS, true)) {
            return false;
        }

        return app(self::class)->write($integration, $kind);
    }

    private function write(Integration $integration, string $kind): bool
    {
        if (! Cache::add('inbound-outcome:'.$integration->id.':'.$kind, 1, 60)) {
            return false;
        }

        $tenant = $this->context->withoutScope(fn () => Tenant::query()->whereKey($integration->tenant_id)->first());

        if (! $tenant) {
            return false;
        }

        $this->context->withTenant($tenant, function () use ($integration, $kind) {
            $fresh = $integration->fresh() ?? $integration;
            $config = (array) $fresh->config;
            $all = (array) ($config['inbound_outcomes'] ?? []);
            $all[$kind] = ['count' => (int) ($all[$kind]['count'] ?? 0) + 1, 'last_at' => now()->toIso8601String()];
            $fresh->forceFill(['config' => array_merge($config, ['inbound_outcomes' => $all])])->saveQuietly();
        });

        return true;
    }

    /**
     * The tally as the board shows it: every kind, a dash (null) where nothing was ever counted, never a zero.
     *
     * @return array<string, array{count:?int, last_at:?string}>
     */
    public static function summary(Integration $integration): array
    {
        $all = (array) ($integration->config['inbound_outcomes'] ?? []);
        $out = [];

        foreach (self::KINDS as $kind) {
            $out[$kind] = isset($all[$kind]['count'])
                ? ['count' => (int) $all[$kind]['count'], 'last_at' => $all[$kind]['last_at'] ?? null]
                : ['count' => null, 'last_at' => null];
        }

        // The older signature tally is the same thing as "refused" and keeps feeding it.
        $legacy = $integration->config['rejected_signatures'] ?? null;

        if (is_array($legacy) && ($out['refused']['count'] ?? null) === null) {
            $out['refused'] = ['count' => (int) ($legacy['count'] ?? 0), 'last_at' => $legacy['last_at'] ?? null];
        }

        return $out;
    }

    /**
     * The newest refusal-type outcome that is later than the last lead which got in: what is wrong right now. Null once
     * a good delivery has come after the last bad one.
     *
     * @return array{kind:string, last_at:string}|null
     */
    public static function standing(Integration $integration, ?CarbonImmutable $lastEvent): ?array
    {
        $summary = self::summary($integration);
        $worst = null;

        // Most serious first: a refusal outranks a body nobody can read.
        foreach (['refused', 'failed', 'stale', 'malformed'] as $kind) {
            $at = $summary[$kind]['last_at'];

            if ($at !== null && ($lastEvent === null || CarbonImmutable::parse($at)->gt($lastEvent))) {
                $worst ??= ['kind' => $kind, 'last_at' => $at];
            }
        }

        return $worst;
    }
}
