<?php

namespace App\Domain\Integrations;

use App\Models\Integration;
use App\Models\PullFailure;
use App\Services\Integrations\LeadPuller;
use App\Support\TenantContext;

/**
 * The rows a source delivered that this workspace could not take in after SourceCoverage::DEAD_AFTER tries, one by one,
 * with the reason (never the contents), and a safe way to try one again.
 *
 * Trying again is a pull of that source: the pull skips what was already taken (idempotent by workspace, source and the
 * platform's own id), so nothing is created twice. A row that still fails keeps counting its tries and stays here.
 * Everything is read through the tenant scope: another workspace's rows are not found.
 */
class DeadLetters
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return array<int,array<string,mixed>> */
    public function list(?string $channel = null): array
    {
        $integrations = Integration::query()->get()->keyBy('id');

        return PullFailure::query()
            ->where('attempts', '>=', SourceCoverage::DEAD_AFTER)
            ->orderByDesc('last_failed_at')
            ->limit(200)
            ->get()
            ->map(function (PullFailure $row) use ($integrations) {
                $integration = $integrations->get($row->integration_id);

                return $integration === null ? null : [
                    'id' => $integration->uuid.':'.$row->row_key,
                    'integration' => $integration->uuid,
                    'channel' => $integration->provider instanceof \BackedEnum ? (string) $integration->provider->value : (string) $integration->provider,
                    'row_key' => $row->row_key,
                    'reason' => (string) $row->error,
                    'attempts' => (int) $row->attempts,
                    'first_failed_at' => $row->first_failed_at?->toIso8601String(),
                    'last_failed_at' => $row->last_failed_at?->toIso8601String(),
                ];
            })
            ->filter(fn ($i) => $i !== null && ($channel === null || $i['channel'] === $channel))
            ->values()
            ->all();
    }

    /** @return array{id:string, ok:bool, result:string} done = the row was taken in; still_failing = it stays here with one more try */
    public function retry(string $id): array
    {
        [$uuid, $rowKey] = array_pad(explode(':', $id, 2), 2, '');
        $integration = preg_match('/^[0-9a-f-]{36}$/i', $uuid) ? Integration::query()->where('uuid', $uuid)->first() : null;
        $row = $integration === null ? null : PullFailure::query()->where('integration_id', $integration->id)->where('row_key', $rowKey)->first();
        $tenant = $this->context->get();

        if ($row === null || $tenant === null || $row->attempts < SourceCoverage::DEAD_AFTER) {
            return ['id' => $id, 'ok' => false, 'result' => 'not_found'];
        }

        $before = (int) $row->attempts;
        app(LeadPuller::class)->pull($tenant, $integration->fresh());

        $still = PullFailure::query()->where('integration_id', $integration->id)->where('row_key', $rowKey)->first();

        if ($still === null) {
            return ['id' => $id, 'ok' => true, 'result' => 'done'];
        }

        // The pull counted this try from where it was; it stays dead until a pull takes it.
        $still->forceFill(['attempts' => max($before + 1, (int) $still->attempts)])->save();

        return ['id' => $id, 'ok' => false, 'result' => 'still_failing'];
    }
}
