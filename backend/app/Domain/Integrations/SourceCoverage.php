<?php

namespace App\Domain\Integrations;

use App\Models\Integration;
use App\Models\LeadSourceEvent;
use App\Models\PullFailure;
use App\Models\WebhookLog;
use Carbon\CarbonImmutable;

/**
 * What a source delivered, in numbers that can be checked against the list behind each one.
 *
 * received      people taken in as new, in the period: distinct leads with a new registration from the channel (the list behind it is the leads filter source_kind=received)
 * duplicates    returning people, kept as events on the same lead: distinct leads with a returning registration (source_kind=duplicates)
 * rejected      deliveries refused: a bad signature counted on the connection, and webhook deliveries logged as rejected or failed
 * failed        rows a pull could not take in and still holds; dead = tried DEAD_AFTER times or more, waiting for a person
 * last_event_at the newest registration; quiet_minutes is how long ago, not a failure by itself
 * platform_count what the platform itself says it holds for the period: null until the platform can be asked with real credentials
 *
 * Read under the tenant scope: a workspace sees its own sources only, however the ids are written.
 */
class SourceCoverage
{
    /** A row that failed this many times stops retrying on its own and is waiting for a person. */
    public const DEAD_AFTER = 5;

    /** @return array<int,array<string,mixed>> */
    public function read(?string $channel = null, int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $since = CarbonImmutable::now()->subDays($days);

        $integrations = Integration::query()->get();
        $channels = collect($integrations)->map(fn (Integration $i) => $this->value($i->provider))->unique()->values();

        if ($channel !== null) {
            $channels = $channels->filter(fn ($c) => $c === $channel)->values();
        }

        $events = LeadSourceEvent::query()
            ->where('received_at', '>=', $since)
            ->whereIn('provider', $channels->all())
            ->selectRaw('provider, count(distinct lead_id) filter (where not was_duplicate) as received, count(distinct lead_id) filter (where was_duplicate) as duplicates, max(received_at) as last_at')
            ->groupBy('provider')
            ->get()->keyBy('provider');

        $logs = WebhookLog::query()
            ->where('received_at', '>=', $since)
            ->whereIn('provider', $channels->all())
            ->whereIn('status', ['rejected', 'failed'])
            ->selectRaw('provider, count(*) as n')->groupBy('provider')->pluck('n', 'provider');

        return $channels->map(function (string $key) use ($integrations, $events, $logs, $days) {
            $mine = $integrations->filter(fn (Integration $i) => $this->value($i->provider) === $key);
            $ids = $mine->pluck('id')->all();
            $row = $events->get($key);
            $last = $row?->last_at ? CarbonImmutable::parse($row->last_at) : null;

            $failed = PullFailure::query()->whereIn('integration_id', $ids)->selectRaw('count(*) as n, count(*) filter (where attempts >= ?) as dead', [self::DEAD_AFTER])->first();
            $signatures = (int) $mine->sum(fn (Integration $i) => (int) ($i->config['rejected_signatures']['count'] ?? 0));

            return [
                'channel' => $key,
                'period_days' => $days,
                'received' => (int) ($row?->received ?? 0),
                'duplicates' => (int) ($row?->duplicates ?? 0),
                'rejected' => (int) ($logs[$key] ?? 0) + $signatures,
                'failed' => (int) ($failed?->n ?? 0),
                'dead' => (int) ($failed?->dead ?? 0),
                'last_event_at' => $last?->toIso8601String(),
                'quiet_minutes' => $last === null ? null : (int) $last->diffInMinutes(now()),
                // Not read yet: asking a platform how many it holds needs the owner's platform app and a real connection.
                'platform_count' => null,
                'platform_count_reason' => 'awaiting_credentials',
            ];
        })->values()->all();
    }

    private function value(mixed $provider): string
    {
        return $provider instanceof \BackedEnum ? (string) $provider->value : (string) $provider;
    }
}
