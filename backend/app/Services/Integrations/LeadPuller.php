<?php

namespace App\Services\Integrations;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Tracking\AttributionBackfill;
use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\PullFailure;
use App\Models\Tenant;
use App\Services\Leads\LeadIngestionService;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Going and asking a source what it has.
 *
 * Five providers implement `fetch()` — Meta, TikTok, Snapchat, LinkedIn and
 * Google Sheets — and until this existed nothing in the product ever called
 * any of them. A workspace could paste a valid TikTok access token, watch the
 * integration go green, and wait forever: there was no command, no job and no
 * schedule on the other side of that token. The push providers worked because
 * the source does the calling. The pull providers did not work at all, and
 * nothing said so.
 */
class LeadPuller
{
    /** An enquiry older than this when it first reaches us is history: filed, never greeted as new. */
    public const HISTORY_AFTER_DAYS = 7;

    /** A catch-up reports its place after this many rows, so a stopped one resumes close to where it was. */
    public const PROGRESS_EVERY = 25;

    public function __construct(
        private ProviderRegistry $registry,
        private LeadIngestionService $ingestion,
        private ApprovedCredentials $approved,
    ) {}

    /**
     * A catch-up (`$catchUpFrom`) is a read of one chosen window on request: rows older than that date are dropped, the
     * rows are taken oldest first and `$progress` is told after every batch (rows processed so far, and the latest filing
     * time taken in, which is the checkpoint a resume starts from). It never moves the source's own last-read time, never
     * opens its back-off, and never marks it refused: the live sync's state belongs to the live sync.
     *
     * @param  (callable(array<string,mixed>):void)|null  $progress
     * @return array{fetched:int, created:int, duplicates:int, skipped:int, updated:int, pages:int, rejected:int, failed:int, error:?string, processed:int, latest_at:?CarbonImmutable, partial:?string}
     */
    public function pull(Tenant $tenant, Integration $integration, bool $history = false, ?CarbonImmutable $catchUpFrom = null, ?callable $progress = null): array
    {
        $result = [
            'fetched' => 0, 'created' => 0, 'duplicates' => 0,
            'skipped' => 0, 'updated' => 0, 'pages' => 0, 'rejected' => 0, 'failed' => 0, 'error' => null,
            'processed' => 0, 'latest_at' => null, 'partial' => null,
        ];

        // WhatsApp shares this table and is not a lead source, so ask before
        // reaching for a provider class that does not exist.
        if (! $this->registry->has($integration->provider)) {
            return $result;
        }

        $provider = $this->registry->get($integration->provider);
        // What the adapter reads; the integration itself is what gets saved.
        $source = app(TenantContext::class)->withTenant($tenant, fn () => $this->approved->resolved($integration));

        if (! $provider->pullsLeadsFor($integration) || ! $provider->isConfigured($source)) {
            return $result;
        }

        if ($history) {
            // Asked for on purpose: read the source from its beginning. A copy, so the flag is never saved.
            $source = (clone $source)->forceFill(['last_synced_at' => null, 'config' => ['all_history' => true] + (array) $source->config]);
        }

        if ($catchUpFrom !== null) {
            $source = (clone $source)->forceFill(['config' => ['catchup_from' => $catchUpFrom->toIso8601String()] + (array) $source->config]);
        }

        $windowFrom = PullWindow::since($source);

        try {
            try {
                $rows = $provider->fetch($source);
            } catch (Throwable $first) {
                // A token borrowed from an approval can be stale inside its kept window. Ask for a new one once
                // before calling the source "refused": that is what separates "reconnect" from "try again".
                if (! $this->approved->borrows($integration) || preg_match('/\b401\b/', $first->getMessage()) !== 1) {
                    throw $first;
                }

                app(TenantContext::class)->withTenant($tenant, fn () => $this->approved->forget($integration));
                $source = app(TenantContext::class)->withTenant($tenant, fn () => $this->approved->resolved($integration));
                $rows = $provider->fetch($source);
            }
        } catch (Throwable $e) {
            /*
             * `last_synced_at` is deliberately not touched on failure.
             *
             * It means "the last time leads actually came through". A source
             * that has been refusing our token for a week would otherwise read
             * as synced a minute ago, which is the same lie the arrivals chart
             * was telling before its timestamps carried a timezone.
             */
            if ($catchUpFrom !== null) {
                $this->recordRun($tenant, $integration, [...$result, 'error' => $e->getMessage()], $windowFrom);

                return [...$result, 'error' => $e->getMessage()];
            }

            $failures = $integration->consecutive_failures + 1;
            $update = [
                'last_error' => Str::limit($e->getMessage(), 500),
                'consecutive_failures' => $failures,
                'next_attempt_at' => now()->addMinutes(Integration::backoffMinutes($failures))
                    ->max($e instanceof RateLimited ? now()->addSeconds($e->retryAfterSeconds) : now()),
            ];

            // A provider that answers 401 or 403 is refusing the credential itself, and retrying every
            // run only repeats the refusal. Mark it so the Integrations page says "reconnect" instead
            // of showing a green connection that has not delivered a lead in days.
            if (preg_match('/\b(401|403)\b/', $e->getMessage()) === 1) {
                $update['status'] = Integration::ERROR;
                // Only a person reconnecting changes that answer, so the scheduled poll does not knock every few minutes:
                // one quiet check a day, in case access was restored on the platform's side, and "reconnect" until then.
                $update['next_attempt_at'] = now()->addHours(24);
            }

            $integration->forceFill($update)->save();
            report($e);
            $this->recordRun($tenant, $integration, [...$result, 'error' => $e->getMessage()], $windowFrom);

            return [...$result, 'error' => $e->getMessage()];
        }

        if ($catchUpFrom !== null) {
            $rows = $this->oldestFirst(PullWindow::fresh($rows, $catchUpFrom));
        }

        $result['fetched'] = count($rows);
        $result['pages'] = (int) ($provider->lastStats()['pages'] ?? 0);
        // A later page or one form failed on its own: what came back is taken below, but the source is not "read up to now".
        $result['partial'] = $provider->lastStats()['partial'] ?? null;

        foreach ($rows as $row) {
            $rowKey = $this->rowKey((array) $row);
            $result['processed']++;
            $filed = $this->submittedAt((array) $row);

            if ($filed !== null && ($result['latest_at'] === null || $filed->gt($result['latest_at']))) {
                $result['latest_at'] = $filed;
            }

            if ($progress !== null && $result['processed'] % self::PROGRESS_EVERY === 0) {
                $progress($result);
            }

            try {
                $incoming = $provider->toIncomingLead((array) $row, $integration);

                /*
                 * A row we have already taken is skipped outright — not
                 * ingested and recorded as a duplicate.
                 *
                 * A poll every quarter hour re-reads the same window, so
                 * without this every lead would log a fresh duplicate event on
                 * every run. The duplicate rate on the arrivals chart exists to
                 * expose a source posting the same payload twice; it would
                 * instead have been dominated by our own polling.
                 */
                if ($this->alreadyTaken($tenant, $integration, $incoming->providerLeadId)) {
                    $result['skipped']++;
                    $result['updated'] += $this->enrichTaken($tenant, $integration, $incoming) ? 1 : 0;

                    continue;
                }

                $submitted = $this->submittedAt((array) $row);
                $outcome = $this->ingestion->ingest($tenant, $incoming, $submitted?->lt(now()->subDays(self::HISTORY_AFTER_DAYS)) ? $submitted : null);

                // The same row taking this time clears an earlier failure.
                app(TenantContext::class)->withTenant($tenant, fn () => PullFailure::where('integration_id', $integration->id)
                    ->where('row_key', $rowKey)->delete());

                if (! $outcome->wasAccepted()) {
                    $result['rejected']++;
                } elseif ($outcome->isDuplicate()) {
                    $result['duplicates']++;
                } else {
                    $result['created']++;
                }
            } catch (Throwable $e) {
                // One malformed row must not cost the rest of the batch.
                $result['failed']++;
                $this->recordFailure($tenant, $integration, $rowKey, $e);
                report($e);
            }
        }

        if ($catchUpFrom === null) {
            /*
             * A partial read keeps the old "last read" time: moving it would shrink the next window past the part that
             * failed, and what was never fetched would be lost without a trace. What was fetched is deduped by id next time.
             */
            $integration->forceFill([
                'last_synced_at' => $result['partial'] === null ? now() : $integration->last_synced_at,
                'last_error' => $result['partial'] === null ? null : Str::limit('partial: '.$result['partial'], 500),
                'consecutive_failures' => 0, 'next_attempt_at' => null,
            ])->save();
        }

        // A poll that found nothing new is the ordinary case, hundreds of times a day: it is not history. A partial read always is.
        if ($result['partial'] !== null || $result['created'] + $result['duplicates'] + $result['failed'] + $result['rejected'] + $result['updated'] > 0) {
            $this->recordRun($tenant, $integration, $result, $windowFrom);
        }

        return $result;
    }

    /**
     * Rows in the order the source filed them, so the checkpoint only ever moves forward over rows already taken. A row
     * whose time cannot be read goes last: it cannot move the checkpoint, and it is skipped by id on the next pass anyway.
     *
     * @param  array<int,mixed>  $rows
     * @return array<int,mixed>
     */
    private function oldestFirst(array $rows): array
    {
        $keyed = array_map(fn ($row, $i) => [is_array($row) ? PullWindow::submittedAt($row)?->getTimestamp() : null, $i, $row], $rows, array_keys($rows));
        usort($keyed, fn ($a, $b) => [$a[0] === null, $a[0], $a[1]] <=> [$b[0] === null, $b[0], $b[1]]);

        return array_map(fn ($k) => $k[2], $keyed);
    }

    /** @param  array<string,mixed>  $result */
    private function recordRun(Tenant $tenant, Integration $integration, array $result, ?CarbonImmutable $windowFrom = null): void
    {
        try {
            app(TenantContext::class)->withTenant($tenant, fn () => IntegrationSyncRun::create([
                'integration_id' => $integration->id,
                'fetched' => $result['fetched'],
                'created' => $result['created'],
                'duplicates' => $result['duplicates'],
                'updated' => $result['updated'],
                'skipped' => $result['skipped'],
                'pages' => $result['pages'],
                'window_from' => $windowFrom,
                // A partial read counts as one failure so the board says "partial" and not "ok".
                'failed' => $result['failed'] + $result['rejected'] + (($result['partial'] ?? null) !== null ? 1 : 0),
                'error' => match (true) {
                    $result['error'] !== null => Str::limit($result['error'], 290),
                    ($result['partial'] ?? null) !== null => Str::limit('partial: '.$result['partial'], 290),
                    default => null,
                },
                'ran_at' => now(),
            ]));
        } catch (Throwable $e) {
            // The history must never cost the pull.
            report($e);
        }
    }

    private function submittedAt(array $row): ?CarbonImmutable
    {
        return PullWindow::submittedAt($row);
    }

    /** The provider's own id when it gave one, otherwise a hash of the row. Never the row itself. */
    private function rowKey(array $row): string
    {
        foreach (['lead_id', 'id', 'leadgen_id', 'row_number'] as $key) {
            if (filled($row[$key] ?? null) && is_scalar($row[$key])) {
                return Str::limit((string) $row[$key], 100, '');
            }
        }

        return 'h:'.md5(json_encode($row));
    }

    /** Kept once per row: a row that keeps failing raises `attempts`, it does not add lines. */
    private function recordFailure(Tenant $tenant, Integration $integration, string $rowKey, Throwable $e): void
    {
        try {
            app(TenantContext::class)->withTenant($tenant, fn () => $this->storeFailure($integration, $rowKey, $e));
        } catch (Throwable $inner) {
            // Keeping the record must never cost the rest of the batch.
            report($inner);
        }
    }

    private function storeFailure(Integration $integration, string $rowKey, Throwable $e): void
    {
        $existing = PullFailure::where('integration_id', $integration->id)->where('row_key', $rowKey)->first();

        if ($existing !== null) {
            $existing->forceFill([
                'error' => Str::limit($e::class, 300),
                'attempts' => $existing->attempts + 1,
                'last_failed_at' => now(),
            ])->save();

            return;
        }

        PullFailure::create([
            'integration_id' => $integration->id,
            'row_key' => $rowKey,
            'error' => Str::limit($e::class, 300),
            'first_failed_at' => now(),
            'last_failed_at' => now(),
        ]);
    }

    /**
     * Ask the source whether it answers, without taking anything from it.
     *
     * Same call as a pull, but no lead is ingested and nothing on the integration changes: no `last_synced_at`,
     * no failure count, no back-off. A button that says "test" must not also have the side effects of "sync".
     *
     * @return array{ok:bool, fetched:int, error:?string}
     */
    public function probe(Integration $integration): array
    {
        if (! $this->registry->has($integration->provider)) {
            return ['ok' => false, 'fetched' => 0, 'error' => 'This integration has no source to test.'];
        }

        $provider = $this->registry->get($integration->provider);

        if (! $provider->pullsLeadsFor($integration)) {
            return ['ok' => false, 'fetched' => 0, 'error' => 'This source delivers by webhook; there is nothing to pull.'];
        }

        $source = $this->approved->resolved($integration);

        if (! $provider->isConfigured($source)) {
            return ['ok' => false, 'fetched' => 0, 'error' => 'Credentials are incomplete.'];
        }

        try {
            return ['ok' => true, 'fetched' => count($provider->fetch($source)), 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'fetched' => 0, 'error' => Str::limit($e->getMessage(), 300)];
        }
    }

    /** Whatever the source now says about the campaign that the lead we already made from this row lacks. Never costs the pull. */
    private function enrichTaken(Tenant $tenant, Integration $integration, IncomingLead $incoming): bool
    {
        try {
            return (bool) app(TenantContext::class)->withTenant($tenant, function () use ($integration, $incoming) {
                $leadId = LeadSourceEvent::query()->where('provider', $integration->provider->value)->where('provider_lead_id', $incoming->providerLeadId)->value('lead_id');
                $lead = $leadId ? Lead::query()->reorder()->find($leadId) : null;

                return $lead !== null && app(AttributionBackfill::class)->enrich($lead, $incoming);
            });
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Have we seen this exact row from this source before?
     *
     * Matched on the id the provider gave it, which is the only identifier
     * that survives the lead being edited, merged or re-engaged on our side.
     */
    private function alreadyTaken(Tenant $tenant, Integration $integration, ?string $providerLeadId): bool
    {
        if (blank($providerLeadId)) {
            // Nothing to match on. The ingestion service still dedupes by phone,
            // so the worst case is a duplicate event rather than a second lead.
            return false;
        }

        return LeadSourceEvent::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('provider', $integration->provider->value)
            ->where('provider_lead_id', $providerLeadId)
            ->exists();
    }
}
