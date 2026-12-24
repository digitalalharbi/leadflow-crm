<?php

namespace App\Domain\Integrations;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Deliveries turned away for a bad signature, counted on the workspace's own integration row so the health board can
 * say "the platform is calling and being refused".
 *
 * Rules, the same for every provider:
 *  - at most one write a minute per integration, so a flood of forged calls is never a flood of updates;
 *  - a delivery that names no integration of ours writes nothing at all;
 *  - Meta and LinkedIn call one app-wide address, so the workspace is read from the body, which is NOT trusted (that
 *    is exactly what failed). It is only used to know which workspace's board should show the refusal, and only when
 *    exactly one active integration claims the page or account. The count is a diagnostic, never an input to leads.
 */
class RejectedDeliveries
{
    public function __construct(private readonly TenantContext $context) {}

    /** Counts one refusal on the integration; false when it was skipped (within the minute, or no active tenant). */
    public function note(Integration $integration): bool
    {
        $last = $integration->config['rejected_signatures']['last_at'] ?? null;

        if ($last !== null && CarbonImmutable::parse($last)->gt(now()->subMinute())) {
            return false;
        }

        $tenant = $this->context->withoutScope(fn () => Tenant::query()->whereKey($integration->tenant_id)->first());

        if (! $tenant) {
            return false;
        }

        $this->context->withTenant($tenant, function () use ($integration) {
            $fresh = $integration->fresh() ?? $integration;
            $config = (array) $fresh->config;
            $count = (int) ($config['rejected_signatures']['count'] ?? 0) + 1;
            $fresh->forceFill(['config' => array_merge($config, ['rejected_signatures' => ['count' => $count, 'last_at' => now()->toIso8601String()]])])->saveQuietly();
        });

        return true;
    }

    /** The one workspace whose Meta connection claims a Page named in a refused delivery; null when none or several do. */
    public function forMetaBody(string $raw): ?Integration
    {
        $body = json_decode($raw, true);
        $pages = [];

        foreach (array_slice((array) (is_array($body) ? ($body['entry'] ?? []) : []), 0, 20) as $entry) {
            foreach ([$entry['id'] ?? null, ...array_map(fn ($c) => $c['value']['page_id'] ?? null, array_slice((array) ($entry['changes'] ?? []), 0, 20))] as $id) {
                if (is_scalar($id) && ctype_digit((string) $id) && strlen((string) $id) <= 30) {
                    $pages[(string) $id] = true;
                }
            }
        }

        if ($pages === []) {
            return null;
        }

        $matches = $this->context->withoutScope(fn () => Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::Meta->value)
            ->where('is_active', true)
            ->where(function ($q) use ($pages) {
                foreach (array_keys($pages) as $page) {
                    $q->orWhereRaw("config->'page_ids' @> ?::jsonb", [json_encode([(string) $page])]);
                }
            })
            ->get());

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** The one workspace whose LinkedIn source reads the sponsored account named in a refused delivery. */
    public function forLinkedInBody(string $raw): ?Integration
    {
        $body = json_decode($raw, true);
        $items = is_array($body) ? (array_is_list($body) ? $body : [$body]) : [];
        $accounts = [];

        foreach (array_slice($items, 0, 20) as $item) {
            if (is_array($item) && preg_match('/^urn:li:sponsoredAccount:(\d{1,20})$/', (string) data_get($item, 'owner.sponsoredAccount', ''), $m) === 1) {
                $accounts[$m[1]] = true;
            }
        }

        if ($accounts === []) {
            return null;
        }

        $matches = $this->context->withoutScope(fn () => Integration::withoutGlobalScopes()
            ->where('provider', IntegrationProvider::LinkedIn->value)
            ->where('is_active', true)
            ->get()
            ->filter(fn (Integration $i) => isset($accounts[(string) ($i->credentials['account_id'] ?? '')]))
            ->values());

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
