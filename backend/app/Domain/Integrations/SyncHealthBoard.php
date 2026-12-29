<?php

namespace App\Domain\Integrations;

use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\LeadSourceEvent;
use App\Models\PullFailure;
use App\Models\WebhookLog;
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
        // Arrivals per source over the window: the rate the silence threshold is measured against (tenant scope applies).
        $arrivals = LeadSourceEvent::query()->where('received_at', '>=', $now->subDays(SilenceThreshold::WINDOW_DAYS))
            ->selectRaw('provider, count(*) as n')->groupBy('provider')->pluck('n', 'provider');

        // Per source, not per provider: two sources of one kind (a default webhook and another form) each keep their own last event.
        // The delivery log says which endpoint, hence which source, took a lead in; a provider with a single source falls back to its events.
        $perSource = WebhookLog::query()->join('webhook_endpoints', 'webhook_endpoints.id', '=', 'webhook_logs.webhook_endpoint_id')
            ->whereIn('webhook_logs.status', ['accepted', 'duplicate'])->whereIn('webhook_endpoints.integration_id', $ids)
            ->selectRaw('webhook_endpoints.integration_id as iid, max(webhook_logs.received_at) as last_at, count(*) filter (where webhook_logs.received_at >= ?) as n', [$now->subDays(SilenceThreshold::WINDOW_DAYS)])
            ->groupBy('webhook_endpoints.integration_id')->get()->keyBy('iid');
        // Providers where at least one source has its own delivery log: there, a source without one has received nothing of its own.
        $attributed = $integrations->filter(fn (Integration $i) => $perSource->has($i->id))->map(fn (Integration $i) => $i->provider->value)->unique()->flip();

        $sources = $integrations->map(function (Integration $integration) use ($now, $runs, $recent, $failing, $events, $arrivals, $perSource, $attributed) {
            $own = $perSource->get($integration->id);
            $sole = ! $attributed->has($integration->provider->value);
            $lastAt = $own?->last_at ?? ($sole ? ($events[$integration->provider->value] ?? null) : null);
            $arrivalsHere = $own !== null ? (int) $own->n : ($sole ? (int) ($arrivals[$integration->provider->value] ?? 0) : 0);

            $provider = $this->registry->get($integration->provider);
            $pull = $provider->pullsLeadsFor($integration);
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
                // The read that counted (last success) apart from the last try and the point the next read resumes from.
                'last_attempt_at' => $latest?->ran_at?->toIso8601String(),
                'last_success_at' => $integration->last_synced_at?->toIso8601String(),
                'checkpoint_at' => $latest?->window_from?->toIso8601String(),
                'connection' => $this->connection($integration, $pull, $configured),
                'delivery' => $this->delivery($integration, $pull, $now, $latest, $lastAt ? CarbonImmutable::parse($lastAt) : null, $arrivalsHere),
                'inbound' => $pull ? null : InboundOutcomes::summary($integration),
                // How long this pushed source may stay quiet, and whether that is the owner's own number (null: measured or the type's default).
                'silence' => $pull ? null : ['hours' => SilenceThreshold::hours($integration->provider, (array) $integration->config, $arrivalsHere), 'owner' => SilenceThreshold::ownerHours((array) $integration->config)],
                'signature_rejections' => ['count' => (int) ($integration->config['rejected_signatures']['count'] ?? 0), 'last_at' => $integration->config['rejected_signatures']['last_at'] ?? null],
                'last_event_at' => $lastAt ? CarbonImmutable::parse($lastAt)->toIso8601String() : null,
                'next_run_at' => $next?->toIso8601String(),
                'last_error' => $integration->last_error,
                'last_error_category' => filled($integration->last_error) ? IntegrationHub::category((string) $integration->last_error) : null,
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
            // What customers wrote in on WhatsApp and email: read by the same rules as a source, listed apart so nothing keyed by provider changes.
            'channels' => app(InboundChannels::class)->rows($now),
            'totals' => [
                'sources' => $sources->count(),
                'healthy' => (int) ($states['ok'] ?? 0),
                // The union of the two lists the rest of the product opens (failing, and silent or late), active sources only: the number is the length of that list.
                'attention' => $sources->where('active', true)->filter(fn (array $s) => self::isFailing($s) || self::isSilent($s))->count(),
                'awaiting' => (int) ($states['awaiting'] ?? 0),
            ],
            'generated_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Whether a source is in trouble, as the board itself says it. The integrations screen, the data-quality list on the
     * home screen and every alert read this and nothing else, so no screen can count a different set.
     *
     * @param  array<string,mixed>  $source  one row of build()['sources']
     */
    public static function isFailing(array $source): bool
    {
        return in_array($source['state'] ?? null, ['failing', 'backoff'], true)
            || (int) ($source['consecutive_failures'] ?? 0) > 0
            || (int) ($source['unresolved_rows'] ?? 0) > 0;
    }

    /**
     * A source that stopped sending: a pull source that is late, or a push source that has been quiet too long.
     *
     * @param  array<string,mixed>  $source
     */
    public static function isSilent(array $source): bool
    {
        return in_array($source['delivery']['status'] ?? null, ['late', 'silent'], true);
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

    /**
     * Whether the link itself stands, apart from whether leads are arriving. The reason is the real one the platform gave.
     *
     * @return array{status: string, reason: ?string}
     */
    private function connection(Integration $integration, bool $pull, bool $configured): array
    {
        return match (true) {
            ! $integration->is_active => ['status' => 'paused', 'reason' => null],
            $pull && ! $configured => ['status' => 'awaiting', 'reason' => 'not_configured'],
            $integration->status === Integration::ERROR && preg_match('/\b(401|403)\b/', (string) $integration->last_error) === 1 => ['status' => 'reconnect', 'reason' => 'token_refused'],
            default => ['status' => 'connected', 'reason' => null],
        };
    }

    /**
     * Whether leads are actually arriving, apart from whether the link stands: a connected source can be silent, and a
     * failing read can sit on a link that is fine.
     *
     * @return array{status: string, reason: ?string, last_event_at: ?string}
     */
    private function delivery(Integration $integration, bool $pull, CarbonImmutable $now, ?IntegrationSyncRun $latest, ?CarbonImmutable $lastEvent, int $arrivals = 0): array
    {
        $at = $lastEvent?->toIso8601String();
        $rejectedAt = $integration->config['rejected_signatures']['last_at'] ?? null;

        if (! $integration->is_active) {
            return ['status' => 'idle', 'reason' => null, 'last_event_at' => $at];
        }

        $silentAfter = SilenceThreshold::hours($integration->provider, (array) $integration->config, $arrivals);

        if ($pull) {
            return match (true) {
                $integration->isBackingOff() => ['status' => 'failing', 'reason' => 'backoff', 'last_event_at' => $at],
                $integration->consecutive_failures > 0 => ['status' => 'failing', 'reason' => 'read_failed', 'last_event_at' => $at],
                // The read works but the platform's own push is being turned away since the last lead that got in.
                $rejectedAt !== null && ($lastEvent === null || CarbonImmutable::parse($rejectedAt)->gt($lastEvent)) => ['status' => 'partial', 'reason' => 'signature_rejected', 'last_event_at' => $at],
                $integration->last_synced_at === null => ['status' => 'never', 'reason' => null, 'last_event_at' => $at],
                $latest !== null && $latest->failed > 0 => ['status' => 'partial', 'reason' => 'row_failures', 'last_event_at' => $at],
                $integration->last_synced_at->lt($now->subMinutes(self::TICK_MINUTES * self::LATE_AFTER_TICKS)) => ['status' => 'late', 'reason' => 'read_late', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
                // Read on time and finding nothing new for longer than this source's own quiet limit: a sheet nobody fills
                // in, or a platform that stopped delivering, is as silent as a form that stopped posting.
                $lastEvent !== null && $lastEvent->lt($now->subHours($silentAfter)) => ['status' => 'silent', 'reason' => 'no_leads_quiet', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
                default => ['status' => 'ok', 'reason' => null, 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
            };
        }

        // What the sender is doing wrong (or we are) since the last lead that got in, each cause by its own name.
        $standing = InboundOutcomes::standing($integration, $lastEvent);

        return match (true) {
            $standing !== null && $standing['kind'] === 'refused' => ['status' => 'failing', 'reason' => 'signature_rejected', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
            $standing !== null && $standing['kind'] === 'failed' => ['status' => 'failing', 'reason' => 'processing_failed', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
            $standing !== null && $standing['kind'] === 'stale' => ['status' => 'partial', 'reason' => 'stale_delivery', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
            $standing !== null && $standing['kind'] === 'malformed' => ['status' => 'partial', 'reason' => 'payload_malformed', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
            $lastEvent === null => ['status' => 'never', 'reason' => null, 'silent_after_hours' => $silentAfter, 'last_event_at' => null],
            $lastEvent->lt($now->subHours($silentAfter)) => ['status' => 'silent', 'reason' => 'no_leads_quiet', 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
            default => ['status' => 'ok', 'reason' => null, 'silent_after_hours' => $silentAfter, 'last_event_at' => $at],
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
