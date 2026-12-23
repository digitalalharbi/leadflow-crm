<?php

namespace App\Support;

use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a job leaves behind when it fails for the last time.
 *
 * `failed_jobs` keeps the payload of the job, and a payload is a customer's name and number. So a `failed()` handler
 * never copies an exception message, a payload or a row into a place a workspace can read: it records the job, the kind
 * of failure and a short reason with anything that looks like a person's detail taken out, on the row the job was
 * working for and in that workspace's own audit trail. Recording can never raise — a handler that throws would hide the
 * failure it was written to show.
 */
final class JobFailures
{
    public const ACTION = 'job.failed';

    /** A short, safe sentence about an exception: its kind, and its message with details removed. */
    public static function reason(?Throwable $e): string
    {
        if ($e === null) {
            return 'unknown';
        }

        return self::clean($e::class.': '.$e->getMessage(), 160);
    }

    /** Strips what must never travel: addresses, long numbers, tokens, query strings, and where the code lives on disk. */
    public static function clean(string $text, int $limit = 160): string
    {
        $text = strtok($text, "\n") ?: '';
        $text = preg_replace('#\s+in\s+\S+\.php(?::\d+)?.*$#s', '', $text) ?? $text;
        // A URL keeps its host and loses the rest: paths and query strings carry ids and tokens.
        $text = preg_replace('#(https?://[^\s/?"\']+)[^\s"\']*#', '$1', $text) ?? $text;
        $text = preg_replace('#(?:/[\w.\-]+){2,}#', '[path]', $text) ?? $text;
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;
        $text = preg_replace('/\b(?:sk|pk|EAA|ya29|xox[a-z])[-_A-Za-z0-9.]{12,}/', '[token]', $text) ?? $text;
        $text = preg_replace('/(?<![\w])\+?[\d\x{0660}-\x{0669}][\d\x{0660}-\x{0669}\s\-]{6,}[\d\x{0660}-\x{0669}]/u', '[number]', $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9_\-]{32,}\b/', '[token]', $text) ?? $text;

        return mb_substr(trim($text), 0, $limit);
    }

    /**
     * One row in the workspace's own audit trail: which job, what it was working on, and why — never the payload.
     *
     * @param  array<string,scalar|null>  $extra  identifiers only (a counter, a platform key), never a name or a number
     */
    public static function record(?int $tenantId, string $job, ?Throwable $e, ?Model $subject = null, array $extra = []): void
    {
        $reason = self::reason($e);

        try {
            Log::error('job.failed', ['job' => $job, 'exception' => $e ? $e::class : null, 'reason' => $reason]);

            if ($tenantId !== null) {
                app(AuditLogger::class)->logForTenant($tenantId, self::ACTION, null, $subject, ['job' => $job, 'reason' => $reason] + $extra);
            }
        } catch (Throwable $inner) {
            // Never in the way of the failure being recorded elsewhere.
            Log::warning('job.failed.record_failed', ['job' => $job, 'exception' => $inner::class]);
        }
    }
}
