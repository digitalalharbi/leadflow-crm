<?php

namespace App\Domain\Queues;

use App\Support\TenantContext;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Which company a failed job belonged to, without anyone reading the job.
 *
 * At dispatch the queue adds one integer to the payload, `mohtam_tenant`: the company that was active when the job was
 * sent (nothing when the platform itself sent it). When the job fails for good, this provider writes that integer into
 * `failed_jobs.tenant_id` and nothing else from the payload. The board then counts failures per company from that
 * column; the payload is never selected or shown. A job with no tag, and every row that failed before this existed, is
 * "unattributed" and is shown as such, never guessed at. Tagging can never stop a failure from being logged.
 */
final class TenantTaggedFailedJobs extends DatabaseUuidFailedJobProvider
{
    public const KEY = 'mohtam_tenant';

    public static function tagDispatches(): void
    {
        Queue::createPayloadUsing(function () {
            $id = app(TenantContext::class)->id();

            return $id === null ? [] : [self::KEY => $id];
        });
    }

    public function log($connection, $queue, $payload, $exception)
    {
        $uuid = parent::log($connection, $queue, $payload, $exception);

        try {
            $tag = json_decode((string) $payload, true)[self::KEY] ?? null;
            if (is_int($tag) && $tag > 0 && Schema::hasColumn($this->table, 'tenant_id')) {
                $this->getTable()->where('uuid', $uuid)->update(['tenant_id' => $tag]);
            }
        } catch (Throwable) {
            // Attribution is a convenience; the failure itself is already recorded.
        }

        return $uuid;
    }
}
