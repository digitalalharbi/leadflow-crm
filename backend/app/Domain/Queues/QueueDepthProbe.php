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
     * @return array<string,array{waiting:int,delayed:int,reserved:int,oldest_age_seconds:?int}>|null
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
                $pushed = is_string($oldest) ? (json_decode($oldest, true)['pushedAt'] ?? null) : null;

                $out[$queue] = [
                    'waiting' => (int) $redis->llen($key),
                    'delayed' => (int) $redis->zcard("{$key}:delayed"),
                    'reserved' => (int) $redis->zcard("{$key}:reserved"),
                    'oldest_age_seconds' => is_numeric($pushed) ? max(0, (int) round(microtime(true) - (float) $pushed)) : null,
                ];
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }
}
