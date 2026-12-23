<?php

namespace App\Domain\Integrations;

use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\LeadSourceEvent;
use App\Models\PullFailure;
use App\Services\Integrations\ProviderRegistry;
use Carbon\CarbonImmutable;

/**
 * One row per lead source: when it last read, what that read did, when it reads next, and whether it is in trouble.
 *
 * Built only from what the product recorded (the integration's own timestamps, the pull history, the pull failures and
 * the source events). A source that was never read says so with nulls, never with zeros.
 */
class SyncHealthBoard
{
    /** The scheduler asks every pull source this often (routes/console.php). */
    public const TICK_MINUTES = 5;

    /** A source that has not read for this many ticks, with nothing holding it back, is late. */
    private const LATE_AFTER_TICKS = 6;

    /** Runs kept per source for the last-run card and the trend line. */
    private const TREND_POINTS = 12;

    public function __construct(private ProviderRegistry $registry) {}

    /** @return array{sources: array<int,array<string,mixed>>, totals: array<string,int>, generated_at: string} */
    public function build(): array
    {
        $now = CarbonImmutable::now();
        $integrations = Integration::query()->orderBy('id')->get()->filter(fn (Integration $i) => $this->registry->has($i->provider));
        $ids = $integrations->pluck('id');

        $runs = IntegrationSyncRun::query()->whereIn('integration_id', $ids)->where('ran_at', '>=', $now->subDay())
            ->orderByDesc('ran_at')->orderByDesc('id')->get()->groupBy('integration_id');
        // Only the newest dozen of each source (the last run and the trend): a source that reads every five minutes
        // has thousands of rows by the end of a month, and this board must not read them all.
        $recent = IntegrationSyncRun::query()
            ->fromSub(
                IntegrationSyncRun::query()->whereIn('integration_id', $ids)
                    ->selectRaw('integration_sync_runs.*, row_number() over (partition by integration_id order by ran_at desc, id desc) as rn'),
                'integration_sync_runs',
            )
            ->where('rn', '<=', self::TREND_POINTS)->orderByDesc('ran_at')->orderByDesc('id')->get()->groupBy('integration_id');
        $failing = PullFailure::query()->whereIn('integration_id', $ids)->selectRaw('integration_id, count(*) as n')->groupBy('integration_id')->pluck('n', 'integration_id');
        $events = LeadSourceEvent::query()->selectRaw('provider, max(received_at) as last_at')->groupBy('provider')->pluck('last_at', 'provider');

        $sources = $integrations->map(function (Integration $integration) use ($now, $runs, $recent, $failing, $events) {
            $provider = $this->registry->get($integration->provider);
            $pull = $provider->pullsLeads();
            $day = $runs->get($integration->id, collect());
            $latest = $recent->get($integration->id, collect())->first();
            $configured = $provider->isConfigured($integration);
            $next = $pull && $integration->is_active && $configured ? $this->nextRun($integration, $now) : null;

            return [
                'id' => $integration->uuid,
                'provider' => $integration->provider->value,
                'name' => $integration->name,
                'mode' => $pull ? 'pull' : 'push',
                'active' => (bool) $integration->is_active,
                'state' => $this->state($integration, $pull, $configured, $now),
                'last_synced_at' => $integration->last_synced_at?->toIso8601String(),
                'last_event_at' => ($events[$integration->provider->value] ?? null) ? CarbonImmutable::parse($events[$integration->provider->value])->toIso8601String() : null,
                'next_run_at' => $next?->toIso8601String(),
                'last_error' => $integration->last_error,
                'consecutive_failures' => $integration->consecutive_failures,
                'unresolved_rows' => (int) ($failing[$integration->id] ?? 0),
                'last_run' => $latest === null ? null : $this->runShape($latest),
                'day' => [
                    'runs' => $day->count(),
                    'fetched' => (int) $day->sum('fetched'),
                    'created' => (int) $day->sum('created'),
                    'updated' => (int) $day->sum('updated'),
                    'deduped' => (int) $day->sum('duplicates') + (int) $day->sum('skipped'),
                    'failed' => (int) $day->sum('failed'),
                ],
                'trend' => $recent->get($integration->id, collect())->take(self::TREND_POINTS)->reverse()->values()
                    ->map(fn (IntegrationSyncRun $r) => ['ran_at' => $r->ran_at->toIso8601String(), 'created' => $r->created, 'failed' => $r->failed, 'error' => $r->error !== null])->all(),
            ];
        })->values();

        $states = $sources->countBy('state');

        return [
            'sources' => $sources->all(),
            'totals' => [
                'sources' => $sources->count(),
                'healthy' => (int) ($states['ok'] ?? 0),
                'attention' => (int) ($states['failing'] ?? 0) + (int) ($states['late'] ?? 0) + (int) ($states['backoff'] ?? 0),
                'awaiting' => (int) ($states['awaiting'] ?? 0),
            ],
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /** The next moment the scheduler will ask this source: after any back-off, on the next tick. */
    public function nextRun(Integration $integration, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $tick = $now->setSecond(0)->addMinutes(self::TICK_MINUTES - ($now->minute % self::TICK_MINUTES));

        return $integration->next_attempt_at !== null && $integration->next_attempt_at->isAfter($now)
            ? CarbonImmutable::instance($integration->next_attempt_at)->max($tick)
            : $tick;
    }

    private function state(Integration $integration, bool $pull, bool $configured, CarbonImmutable $now): string
    {
        return match (true) {
            ! $integration->is_active => 'paused',
            ! $configured && $pull => 'awaiting',
            ! $pull => 'push',
            $integration->status === Integration::ERROR || $integration->consecutive_failures > 0 => $integration->isBackingOff() ? 'backoff' : 'failing',
            $integration->last_synced_at === null => 'awaiting',
            $integration->last_synced_at->lt($now->subMinutes(self::TICK_MINUTES * self::LATE_AFTER_TICKS)) => 'late',
            default => 'ok',
        };
    }

    /** @return array<string,mixed> */
    private function runShape(IntegrationSyncRun $run): array
    {
        return [
            'ran_at' => $run->ran_at->toIso8601String(),
            'fetched' => $run->fetched, 'created' => $run->created, 'updated' => $run->updated,
            'deduped' => $run->duplicates + $run->skipped, 'failed' => $run->failed,
            'pages' => $run->pages, 'window_from' => $run->window_from?->toIso8601String(),
            'error' => $run->error,
        ];
    }
}
