<?php

namespace App\Domain\Conversions;

use App\Models\ConversionExport;
use App\Models\ConversionExportAttempt;

/**
 * Writing the response log, and keeping what a platform said from carrying anything it should not.
 */
final class ConversionLedger
{
    /** A platform's reply, shortened, with tokens, long hex digests (hashed identifiers) and emails masked. */
    public static function excerpt(?string $body): ?string
    {
        if ($body === null || $body === '') {
            return null;
        }

        $body = preg_replace('/(access_token|token|secret|authorization|developer-token)(["\'=:\s]+)[^"\'&\s,}]+/i', '$1$2[masked]', $body) ?? $body;
        $body = preg_replace('/\b[a-f0-9]{32,}\b/i', '[hash]', $body) ?? $body;
        $body = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[email]', $body) ?? $body;
        $body = preg_replace('/\+?\d{9,15}/', '[number]', $body) ?? $body;

        return mb_substr($body, 0, 300);
    }

    /** @param  array<string,mixed>  $summary */
    public static function attempt(ConversionExport $export, string $outcome, ?int $http = null, ?string $reason = null, ?string $response = null, array $summary = []): ConversionExportAttempt
    {
        $at = now();
        $export->forceFill(['last_attempt_at' => $at])->save();

        return ConversionExportAttempt::create([
            'conversion_export_id' => $export->id,
            'event_id' => $export->externalEventId(),
            'platform' => $export->platform,
            'outcome' => $outcome,
            'http_status' => $http,
            'reason' => $reason,
            'response_excerpt' => self::excerpt($response),
            'summary' => $summary === [] ? null : $summary,
            'attempted_at' => $at,
            'created_at' => $at,
        ]);
    }
}
