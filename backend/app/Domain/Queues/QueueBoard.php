<?php

namespace App\Domain\Queues;

use App\Jobs\QueueHeartbeat;
use App\Support\JobFailures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The platform owner's view of the queues: which job classes are failing, how often, since when and why, and how deep
 * each queue is.
 *
 * `failed_jobs` rows carry the whole payload of the job, and a payload is a customer. So the board is built from what is
 * safe to show — the job class, the queue, counts, times and a short reason run through `JobFailures::clean` — and the
 * payload is never selected, decoded or returned. It is the platform's, not a workspace's: nothing here is tenant data.
 */
class QueueBoard
{
    /** How far back the board looks, in days. Older failures are history, not a problem to act on. */
    public const WINDOW_DAYS = 7;

    private const CLASS_LIMIT = 50;

    private const RECENT_PER_CLASS = 5;

    public function __construct(private readonly QueueDepthProbe $depth) {}

    /** @return array<string,mixed> */
    public function report(): array
    {
        $since = now()->subDays(self::WINDOW_DAYS);
        $day = now()->subDay();

        $classes = $this->classes($since, $day);
        $queues = $this->queues($classes);
        $pulse = Cache::get(QueueHeartbeat::KEY);

        return [
            'generated_at' => now()->toIso8601String(),
            'window_days' => self::WINDOW_DAYS,
            'connection' => (string) config('queue.default'),
            'worker_heartbeat_age_seconds' => is_numeric($pulse) ? max(0, now()->timestamp - (int) $pulse) : null,
            'totals' => [
                'failed_24h' => array_sum(array_column($classes, 'count_24h')),
                'failed_window' => array_sum(array_column($classes, 'count_window')),
                'classes' => count($classes),
                // How many of the window's failures name a company (the rest are unattributed: sent by the platform, or failed before tagging). Null when the column is not there yet.
                'attributed_window' => $this->attributed($since),
            ],
            'classes' => $classes,
            'queues' => $queues,
        ];
    }

    private function attributed(\DateTimeInterface $since): ?int
    {
        try {
            return Schema::hasColumn('failed_jobs', 'tenant_id')
                ? (int) DB::table('failed_jobs')->where('failed_at', '>=', $since)->whereNotNull('tenant_id')->count()
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array<string,mixed>> */
    private function classes(\DateTimeInterface $since, \DateTimeInterface $day): array
    {
        try {
            $jobSql = "coalesce(substring(payload from '\"displayName\":\"([^\"]+)\"'), 'unknown')";

            $groups = DB::table('failed_jobs')
                ->where('failed_at', '>=', $since)
                ->selectRaw("queue, {$jobSql} as job, count(*) as total, count(*) filter (where failed_at >= ?) as last_day, max(failed_at) as last_failed_at", [$day])
                ->groupByRaw("queue, {$jobSql}")
                ->orderByRaw('last_day desc, max(failed_at) desc')
                ->limit(self::CLASS_LIMIT)
                ->get();

            // Newest first; the exception is cut in the database so a huge trace never travels. The payload is not selected.
            $recent = DB::table('failed_jobs')
                ->where('failed_at', '>=', $since)
                ->selectRaw("id, queue, {$jobSql} as job, failed_at, left(exception, 400) as reason")
                ->orderByDesc('id')
                ->limit(600)
                ->get()
                ->groupBy(fn ($row) => $row->queue.'|'.$row->job);

            $hourly = DB::table('failed_jobs')
                ->where('failed_at', '>=', $day)
                ->selectRaw("queue, {$jobSql} as job, date_trunc('hour', failed_at) as hour, count(*) as n")
                ->groupByRaw("queue, {$jobSql}, date_trunc('hour', failed_at)")
                ->get()
                ->groupBy(fn ($row) => $row->queue.'|'.$row->job);
        } catch (Throwable) {
            return [];
        }

        return $groups->map(function ($group) use ($recent, $hourly) {
            $key = $group->queue.'|'.$group->job;
            $rows = $recent->get($key, collect())->take(self::RECENT_PER_CLASS);

            return [
                'job' => self::className((string) $group->job),
                'queue' => (string) $group->queue,
                'count_24h' => (int) $group->last_day,
                'count_window' => (int) $group->total,
                'last_failed_at' => $group->last_failed_at ? Carbon::parse($group->last_failed_at)->toIso8601String() : null,
                'reason' => $rows->isNotEmpty() ? JobFailures::clean((string) $rows->first()->reason) : null,
                'hourly' => $this->hours($hourly->get($key, collect())),
                'recent' => $rows->map(fn ($row) => [
                    'failed_at' => Carbon::parse($row->failed_at)->toIso8601String(),
                    'reason' => JobFailures::clean((string) $row->reason),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /** Twenty-four counts, oldest hour first, so a bar per hour reads left to right (or right to left in Arabic). */
    private function hours($rows): array
    {
        $byHour = [];

        foreach ($rows as $row) {
            $byHour[Carbon::parse($row->hour)->format('Y-m-d H')] = (int) $row->n;
        }

        $series = [];

        for ($i = 23; $i >= 0; $i--) {
            $series[] = $byHour[now()->subHours($i)->format('Y-m-d H')] ?? 0;
        }

        return $series;
    }

    /**
     * Every queue worth showing: the ones the application uses plus any that has failures — a queue we never named but
     * that jobs failed on still deserves a row. Depth is `null` when Redis cannot be read.
     *
     * @param  list<array<string,mixed>>  $classes
     * @return list<array<string,mixed>>
     */
    private function queues(array $classes): array
    {
        $names = array_values(array_unique(array_merge(
            ['default', 'heavy', (string) config('leadflow_mail.queue', 'default'), (string) config('leadflow_alerts.whatsapp.queue', 'default')],
            array_column($classes, 'queue'),
        )));

        $depth = $this->depth->read($names);

        return array_map(fn (string $name) => [
            'name' => $name,
            'waiting' => $depth[$name]['waiting'] ?? null,
            'delayed' => $depth[$name]['delayed'] ?? null,
            'reserved' => $depth[$name]['reserved'] ?? null,
            'oldest_age_seconds' => $depth[$name]['oldest_age_seconds'] ?? null,
            'oldest_job' => $depth[$name]['oldest_job'] ?? null,
            'oldest_attempts' => $depth[$name]['oldest_attempts'] ?? null,
            'failed_24h' => (int) array_sum(array_map(fn ($c) => $c['queue'] === $name ? $c['count_24h'] : 0, $classes)),
        ], $names);
    }

    /** The class's short name, and only if it looks like one: the board never prints something a payload could have shaped. */
    private static function className(string $displayName): string
    {
        $name = str_replace('\\\\', '\\', $displayName);
        $short = class_basename(explode('@', $name)[0]);

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,80}$/', $short) === 1 ? $short : 'unknown';
    }
}
