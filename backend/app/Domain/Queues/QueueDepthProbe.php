<?php

namespace App\Domain\Queues;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * How many jobs are waiting, and how long the oldest has waited, for each queue — read from Redis, where the jobs are.
 * A queue that cannot be read is `null`, never zero: "nothing waiting" and "could not look" are different answers.
 */
class QueueDepthProbe
{
    /**
     * @param  list<string>  $queues
     * @return array<string,array{waiting:int,delayed:int,reserved:int,oldest_age_seconds:?int,oldest_job:?string,oldest_attempts:?int}>|null
     */
    public function read(array $queues): ?array
    {
        if (config('queue.default') !== 'redis') {
            return null;
        }

        try {
            $redis = Redis::connection((string) config('queue.connections.redis.connection', 'default'));
            $out = [];

            foreach ($queues as $queue) {
                $key = "queues:{$queue}";
                $oldest = $redis->lindex($key, 0);
                $head = is_string($oldest) ? (json_decode($oldest, true) ?: []) : [];
                $pushed = $head['pushedAt'] ?? null;
                // Only the class name and the attempt count of the oldest waiting job are read (never its data), so the
                // owner can tell a job that keeps coming back from one that was simply never picked up.
                $class = class_basename(str_replace('\\\\', '\\', (string) ($head['displayName'] ?? '')));

                $out[$queue] = [
                    'waiting' => (int) $redis->llen($key),
                    'delayed' => (int) $redis->zcard("{$key}:delayed"),
                    'reserved' => (int) $redis->zcard("{$key}:reserved"),
                    'oldest_job' => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,80}$/', $class) === 1 ? $class : null,
                    'oldest_attempts' => isset($head['attempts']) && is_numeric($head['attempts']) ? (int) $head['attempts'] : null,
                    'oldest_age_seconds' => is_numeric($pushed) ? max(0, (int) round(microtime(true) - (float) $pushed)) : null,
                ];
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }
}
