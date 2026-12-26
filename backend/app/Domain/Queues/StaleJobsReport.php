<?php

namespace App\Domain\Queues;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * A read-only look at what is waiting on one queue, by job class: how many, how old, how many tries, and whether the
 * class could reach a customer. It deletes nothing and replays nothing; whatever is done about a class is the owner's
 * decision, taken from this answer. Only class names and counts are read, never a payload.
 */
class StaleJobsReport
{
    /** At most this many waiting jobs are read from the head of the queue, so the look is cheap on a long queue. */
    public const SAMPLE = 500;

    /** A class whose name says it sends, notifies or spends: replaying or leaving it may reach a customer. */
    private const SENDERS = '/(Send|Notify|Notification|Email|Mail|Whatsapp|Sms|Message|Broadcast|Webhook|Deliver|Dispatch|Campaign|Alert|Digest|Reminder|Post|Publish|Charge|Invoice)/i';

    /** A class whose name says it only recomputes or reads: safe to run late, or to drop. */
    private const READERS = '/^(Sync|Refresh|Recompute|Rebuild|Measure|Sweep|Probe|Score|Scan|Cleanup|Prune|Index|Warm|Build|Import|Export|Evaluate|Detect|Aggregate|Snapshot)/';

    public static function classify(string $class): string
    {
        if (preg_match(self::SENDERS, $class) === 1) {
            return 'sender';
        }

        return preg_match(self::READERS, $class) === 1 ? 'safe' : 'unknown';
    }

    /** @return array{queue:string,sampled:int,waiting:int,classes:list<array{job:string,count:int,oldest_age_seconds:?int,max_attempts:int,kind:string}>}|null */
    public function read(string $queue): ?array
    {
        if (config('queue.default') !== 'redis') {
            return null;
        }

        try {
            $redis = Redis::connection((string) config('queue.connections.redis.connection', 'default'));
            $key = "queues:{$queue}";
            $rows = $redis->lrange($key, 0, self::SAMPLE - 1);
            $by = [];

            foreach ($rows as $raw) {
                $job = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
                $class = class_basename(str_replace('\\\\', '\\', (string) ($job['displayName'] ?? '')));
                $class = preg_match('/^[A-Za-z][A-Za-z0-9_]{0,80}$/', $class) === 1 ? $class : 'Unreadable';
                $pushed = $job['pushedAt'] ?? null;
                $age = is_numeric($pushed) ? max(0, (int) round(microtime(true) - (float) $pushed)) : null;

                $row = $by[$class] ?? ['job' => $class, 'count' => 0, 'oldest_age_seconds' => null, 'max_attempts' => 0, 'kind' => $class === 'Unreadable' ? 'unknown' : self::classify($class)];
                $row['count']++;
                $row['oldest_age_seconds'] = $age === null ? $row['oldest_age_seconds'] : max($row['oldest_age_seconds'] ?? 0, $age);
                $row['max_attempts'] = max($row['max_attempts'], (int) ($job['attempts'] ?? 0));
                $by[$class] = $row;
            }

            usort($by, fn ($a, $b) => $b['count'] <=> $a['count']);

            return ['queue' => $queue, 'sampled' => count($rows), 'waiting' => (int) $redis->llen($key), 'classes' => array_values($by)];
        } catch (Throwable) {
            return null;
        }
    }
}
