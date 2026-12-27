<?php

namespace App\Services\Integrations;

use App\Enums\IntegrationProvider;
use App\Models\Integration;
use App\Models\IntegrationCatchup;
use App\Models\LeadSourceEvent;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * A retrospective read of a source since a chosen date, through the same puller and providers the live sync uses.
 *
 * - Idempotent: a row is skipped by the id the platform gave it (tenant + provider + external id), so reading the same
 *   window twice, or the live sync and a catch-up overlapping, never makes a second lead or a second event.
 * - Resumable: the latest filing time taken in is saved every few rows; a resume reads from there (minus a day of slack,
 *   which the id check makes harmless), never from the chosen date again.
 * - Honest numbers: the source's event and lead counts are taken before the first pass and after the last, and what the
 *   pass found is kept apart (read, new, already had, failed). The live sync's own state is never touched.
 */
class SourceCatchUp
{
    /** Providers whose reads honour a start date. X exports by job and window, so it is not offered. */
    private const SUPPORTED = [IntegrationProvider::Meta, IntegrationProvider::TikTok, IntegrationProvider::LinkedIn, IntegrationProvider::GoogleSheets];

    /** The most pages one pass walks (the providers' history budget). */
    public const PAGE_CAP = 50;

    /** Furthest back a person can ask for. */
    public const MAX_DAYS = 730;

    public function __construct(private readonly LeadPuller $puller, private readonly ProviderRegistry $registry, private readonly TenantContext $context) {}

    public function supports(Integration $integration): bool
    {
        return in_array($integration->provider, self::SUPPORTED, true) && $this->registry->has($integration->provider) && $this->registry->get($integration->provider)->pullsLeadsFor($integration);
    }

    /** The source's own numbers: filed events, and the distinct people they belong to. */
    public function counts(Tenant $tenant, Integration $integration): array
    {
        $base = fn () => LeadSourceEvent::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('provider', $integration->provider->value);

        return ['events' => $base()->count(), 'leads' => $base()->distinct()->count('lead_id')];
    }

    /** Runs (or resumes) one catch-up. Never throws for a source that refuses: the refusal is the result. */
    public function run(IntegrationCatchup $catchup): IntegrationCatchup
    {
        $tenant = $this->context->withoutScope(fn () => Tenant::query()->whereKey($catchup->tenant_id)->where('is_active', true)->first());
        $integration = $tenant ? $this->context->withTenant($tenant, fn () => Integration::query()->find($catchup->integration_id)) : null;

        if (! $tenant || ! $integration || ! $integration->is_active || ! $this->supports($integration)) {
            return $this->save($tenant, $catchup, ['status' => IntegrationCatchup::FAILED, 'last_error' => 'source_unavailable', 'finished_at' => now()]);
        }

        $first = $catchup->before_counts === null;
        $from = CarbonImmutable::instance($catchup->since_at);

        if ($catchup->checkpoint_at !== null) {
            $from = $from->max(CarbonImmutable::instance($catchup->checkpoint_at)->subDay());
        }

        $catchup = $this->save($tenant, $catchup, [
            'status' => IntegrationCatchup::RUNNING, 'attempts' => $catchup->attempts + 1, 'last_error' => null, 'finished_at' => null,
            'started_at' => $catchup->started_at ?? now(),
            'before_counts' => $first ? $this->counts($tenant, $integration) : $catchup->before_counts,
        ]);

        // What this pass finds is added to what earlier passes of the same catch-up found.
        $base = $catchup->only(['created', 'duplicates', 'skipped', 'failed']);

        $save = function (array $r) use ($tenant, &$catchup, $base) {
            $catchup = $this->save($tenant, $catchup, $this->progress($base, $r) + ($r['latest_at'] !== null ? ['checkpoint_at' => $this->forward($catchup, $r['latest_at'])] : []));
        };

        $result = $this->puller->pull($tenant, $integration, catchUpFrom: $from, progress: $save);

        if ($result['error'] !== null) {
            return $this->save($tenant, $catchup, $this->progress($base, $result) + [
                'status' => IntegrationCatchup::FAILED, 'last_error' => Str::limit(preg_match('/\b(401|403)\b/', $result['error']) === 1 ? 'token_refused' : 'read_failed', 120, ''), 'finished_at' => now(),
            ]);
        }

        // A pass closes only when every row the source returned is accounted for as new, already had, refused or failed.
        $reconciled = $this->accountedFor($result) >= (int) $result['fetched'];

        return $this->save($tenant, $catchup, $this->progress($base, $result) + [
            // A read that used every page it is allowed may have left older rows unread: said, never hidden.
            'status' => $reconciled ? IntegrationCatchup::DONE : IntegrationCatchup::UNRECONCILED, 'finished_at' => now(),
            'last_error' => ! $reconciled ? 'coverage_gap' : ($result['pages'] >= self::PAGE_CAP ? 'page_cap' : null),
            'after_counts' => $this->counts($tenant, $integration),
            'checkpoint_at' => $result['latest_at'] !== null ? $this->forward($catchup, $result['latest_at']) : $catchup->checkpoint_at,
        ]);
    }

    /** Rows of this pass that ended somewhere: new, a returning person, already taken, refused or failed. @param  array<string,mixed>  $r */
    private function accountedFor(array $r): int
    {
        return (int) $r['created'] + (int) $r['duplicates'] + (int) $r['skipped'] + (int) $r['rejected'] + (int) $r['failed'];
    }

    /** @param  array<string,mixed>  $base @param  array<string,mixed>  $r */
    private function progress(array $base, array $r): array
    {
        return [
            // The window and the place in it are this pass's; what was found accumulates over passes (a re-read row is "skipped").
            'fetched' => (int) $r['fetched'], 'processed' => (int) $r['processed'],
            'created' => (int) $base['created'] + (int) $r['created'], 'duplicates' => (int) $base['duplicates'] + (int) $r['duplicates'],
            'skipped' => (int) $base['skipped'] + (int) $r['skipped'], 'failed' => (int) $base['failed'] + (int) $r['failed'] + (int) $r['rejected'],
        ];
    }

    /** The checkpoint only moves forward. */
    private function forward(IntegrationCatchup $catchup, CarbonImmutable $to): CarbonImmutable
    {
        return $catchup->checkpoint_at !== null && $catchup->checkpoint_at->gt($to) ? CarbonImmutable::instance($catchup->checkpoint_at) : $to;
    }

    /** @param  array<string,mixed>  $attributes */
    private function save(?Tenant $tenant, IntegrationCatchup $catchup, array $attributes): IntegrationCatchup
    {
        $write = function () use ($catchup, $attributes) {
            $catchup->forceFill($attributes)->save();

            return $catchup;
        };

        return $tenant ? $this->context->withTenant($tenant, $write) : $write();
    }
}
