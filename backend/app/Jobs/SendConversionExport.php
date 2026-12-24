<?php

namespace App\Jobs;

use App\Domain\Conversions\ConversionCredentials;
use App\Domain\Conversions\ConversionLedger;
use App\Domain\Conversions\ExporterRegistry;
use App\Domain\Conversions\OutcomeGate;
use App\Models\ConversionExport;
use App\Models\ConversionExportAttempt;
use App\Support\JobFailures;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Uploads one conversion.
 *
 * The important behaviour is what it does when it cannot. An unconfigured
 * integration is left in `awaiting_credentials` and not retried: a workspace
 * that has not connected Meta has not done anything wrong, and burning three
 * retries plus a failed-job alert against every won lead turns a setup step
 * into an alert storm — the kind that teaches a team to ignore alerts.
 *
 * A genuine API failure does retry, because that is a condition that passes.
 */
class SendConversionExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** Minutes, widening: an ad platform having a bad hour is common. */
    public array $backoff = [60, 300, 1800];

    public function __construct(public readonly int $exportId) {}

    public function handle(ExporterRegistry $registry, TenantContext $tenants): void
    {
        $export = ConversionExport::withoutGlobalScopes()->find($this->exportId);

        if (! $export || $export->status === ConversionExport::SENT) {
            return;
        }

        $tenants->withTenant($export->tenant, function () use ($export, $registry) {
            $export = ConversionExport::query()->with('lead')->find($export->id);
            $lead = $export?->lead;

            if (! $export || ! $lead || $export->status === ConversionExport::SENT) {
                return;
            }

            $credentials = ConversionCredentials::for($export->platform, true);

            // Every decision that needs no network call, made again now: consent can be withdrawn and a platform
            // switched off after the outcome was recorded.
            $verdict = OutcomeGate::evaluate($export, $lead, $credentials, checkCredentials: true);

            if ($verdict['status'] !== ConversionExport::PENDING) {
                $export->update([
                    'status' => $verdict['status'],
                    'blocked_reason' => $verdict['reason'],
                    'consent_state' => OutcomeGate::consentState($lead),
                    'last_error' => null,
                ]);

                // A held-back outcome is written to the response log only when it is a refusal worth explaining.
                if (in_array($verdict['status'], [ConversionExport::BLOCKED_CONSENT, ConversionExport::UNSUPPORTED], true)) {
                    ConversionLedger::attempt($export, ConversionExportAttempt::BLOCKED, reason: $verdict['reason']);
                }

                return;
            }

            // Claimed with one UPDATE: of two workers holding the same job only one gets a row back.
            $claimed = ConversionExport::query()->whereKey($export->id)
                ->whereIn('status', [ConversionExport::PENDING, ConversionExport::AWAITING_CREDENTIALS, ConversionExport::FAILED])
                ->update(['status' => ConversionExport::SENDING, 'blocked_reason' => null]);

            if ($claimed === 0) {
                return;
            }

            $export->refresh();
            $result = $registry->get($export->platform)->send($export, $credentials);

            $export->update([
                'attempts' => $export->attempts + 1,
                'request_summary' => $result['summary'],
                'status' => $result['ok'] ? ConversionExport::SENT : ConversionExport::FAILED,
                'last_error' => $result['ok'] ? null : ($result['error'] ?? 'Unknown error'),
                'sent_at' => $result['ok'] ? now() : null,
            ]);

            $httpStatus = $result['status'] ?? null;
            ConversionLedger::attempt(
                $export,
                $result['ok'] ? ConversionExportAttempt::ACCEPTED : ($httpStatus === null ? ConversionExportAttempt::ERROR : ConversionExportAttempt::REJECTED),
                $httpStatus,
                null,
                $result['ok'] ? ($result['response'] ?? null) : ($result['response'] ?? $result['error'] ?? null),
                $result['summary'] ?? [],
            );

            // Retried by the queue, not by a loop here, so the backoff applies.
            if (! $result['ok']) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 1800);
            }
        });
    }

    /** After the last try the conversion is failed, with a clean reason — not left "pending" for a sweep to try for ever. */
    public function failed(?Throwable $e): void
    {
        $export = ConversionExport::withoutGlobalScopes()->find($this->exportId);

        if ($export && $export->status !== ConversionExport::SENT) {
            $export->forceFill(['status' => ConversionExport::FAILED, 'last_error' => JobFailures::reason($e)])->save();
        }

        JobFailures::record($export?->tenant_id, 'SendConversionExport', $e, $export);
    }
}
