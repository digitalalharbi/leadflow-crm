<?php

namespace App\Domain\Queues;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Puts one job class's recent failures back on its queue, on the platform owner's say-so.
 *
 * The payload of a failed job is a customer, so it is never selected or decoded here: only the id (uuid), the queue and
 * the class name are read, and the retry itself is Laravel's `queue:retry`. Capped, and limited to the board's window so
 * a year-old failure is never replayed by accident.
 */
class QueueRetry
{
    public const LIMIT = 50;

    /** @return int how many failures were put back on the queue */
    public function run(?string $queue, ?string $job, ?int $tenantId = null): int
    {
        $jobSql = "coalesce(substring(payload from '\"displayName\":\"([^\"]+)\"'), 'unknown')";

        $uuids = DB::table('failed_jobs')
            ->when($queue !== null, fn ($q) => $q->where('queue', $queue))
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('failed_at', '>=', now()->subDays(QueueBoard::WINDOW_DAYS))
            ->selectRaw("uuid, {$jobSql} as job")
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->filter(fn ($row) => $job === null || class_basename(str_replace('\\\\', '\\', (string) $row->job)) === $job)
            ->pluck('uuid')
            ->take(self::LIMIT)
            ->all();

        if ($uuids === []) {
            return 0;
        }

        Artisan::call('queue:retry', ['id' => $uuids]);

        return count($uuids);
    }
}
