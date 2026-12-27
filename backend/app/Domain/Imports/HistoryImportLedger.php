<?php

namespace App\Domain\Imports;

use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\Tenant;
use App\Services\Leads\PhoneNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A file of old enquiries goes in three steps a person can see: analysed (nothing is written), approved by a named person,
 * and, if it was wrong, rolled back.
 *
 * Only a workspace the platform owner has named (`integrations.history_import.workspaces`, empty by default) may do any of it,
 * so a real customer's workspace is never touched by default. Everything here reads and writes through the tenant scope.
 */
class HistoryImportLedger
{
    /** Rows listed in the report as examples of what would be refused. */
    private const SAMPLES = 10;

    public function __construct(private readonly PhoneNormalizer $phones) {}

    public function allowed(Tenant $tenant): bool
    {
        return in_array($tenant->slug, (array) config('integrations.history_import.workspaces', []), true);
    }

    /**
     * Read the file with the saved mapping and count what filing it would do. Writes nothing but the report itself.
     *
     * @return array<string,mixed>
     */
    public function dryRun(Import $import): array
    {
        $path = $import->getRawOriginal('path');

        if (! Storage::exists($path)) {
            return ['error' => 'file_missing'];
        }

        $mapping = $import->mapping ?? [];
        $handle = fopen(Storage::path($path), 'r');
        $headers = fgetcsv($handle) ?: [];
        $headers[0] = isset($headers[0]) ? preg_replace('/^\x{FEFF}/u', '', $headers[0]) : '';

        $phones = [];
        $rows = $noPhone = $noDate = $badDate = 0;
        $samples = [];
        $first = $last = null;

        while (($row = fgetcsv($handle)) !== false) {
            $rows++;
            $raw = array_combine($headers, array_pad(array_slice($row, 0, count($headers)), count($headers), null));
            $mapped = [];

            foreach ($mapping as $header => $target) {
                if (isset($raw[$header]) && $raw[$header] !== '') {
                    $mapped[$target] = trim((string) $raw[$header]);
                }
            }

            $phone = $this->phones->normalize($mapped['phone'] ?? null);
            $date = $this->date($mapped['received_at'] ?? null);

            if ($phone === null) {
                $noPhone++;
                $samples[] = ['row' => $rows + 1, 'reason' => 'no_valid_phone'];

                continue;
            }

            if (($mapped['received_at'] ?? null) === null) {
                $noDate++;
                $samples[] = ['row' => $rows + 1, 'reason' => 'no_date'];

                continue;
            }

            if ($date === null) {
                $badDate++;
                $samples[] = ['row' => $rows + 1, 'reason' => 'bad_date'];

                continue;
            }

            $phones[$phone] = ($phones[$phone] ?? 0) + 1;
            $first = $first === null || $date->lt($first) ? $date : $first;
            $last = $last === null || $date->gt($last) ? $date : $last;
        }

        fclose($handle);

        $known = $phones === [] ? 0 : Lead::query()->whereIn('phone_normalized', array_keys($phones))->count();
        $valid = array_sum($phones);

        return [
            'rows' => $rows,
            'valid' => $valid,
            'refused' => $noPhone + $noDate + $badDate,
            'refused_by_reason' => array_filter(['no_valid_phone' => $noPhone, 'no_date' => $noDate, 'bad_date' => $badDate]),
            'unique_customers' => count($phones),
            // People already in the workspace: they get an extra registration, never a second row.
            'already_known' => $known,
            'new_customers' => count($phones) - $known,
            'repeat_registrations' => $valid - count($phones),
            'first_at' => $first?->toIso8601String(),
            'last_at' => $last?->toIso8601String(),
            'samples' => array_slice($samples, 0, self::SAMPLES),
        ];
    }

    /**
     * What a finished (or rolled back) history import did, set against what the file held. Read only, and counts and
     * reason codes only: no name, phone, email or row content leaves here. A number that cannot be known is null
     * (shown as a dash), never zero: no analysis means no source count, and an import not yet filed has no outcome.
     *
     * @return array<string,mixed>
     */
    public function reconcile(Import $import): array
    {
        $source = $import->dry_run_report['rows'] ?? null;
        $refused = $import->dry_run_report['refused_by_reason'] ?? null;
        $filed = in_array($import->status, [Import::COMPLETED], true);

        if (! $filed) {
            return ['source_rows' => $source, 'filed' => false, 'imported' => null, 'duplicate' => null, 'failed' => null, 'rolled_back' => null,
                'unmatched' => null, 'matches' => null, 'failed_by_reason' => null, 'refused_in_analysis' => $refused];
        }

        $by = ImportRow::query()->where('import_id', $import->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $imported = (int) ($by['imported'] ?? 0);
        $duplicate = (int) ($by['duplicate'] ?? 0);
        $failed = (int) ($by['failed'] ?? 0);
        $rolled = (int) ($by['rolled_back'] ?? 0);
        $accounted = $imported + $duplicate + $failed + $rolled;

        // The reason is a short code the importer wrote; anything else (an exception text could carry a value) is only "other".
        $reasons = ImportRow::query()->where('import_id', $import->id)->where('status', 'failed')->selectRaw('error, count(*) as n')->groupBy('error')->pluck('n', 'error')
            ->reduce(function (array $out, $n, $error) {
                $key = preg_match('/^[a-z_]{1,40}$/', (string) $error) === 1 ? (string) $error : 'other';
                $out[$key] = ($out[$key] ?? 0) + (int) $n;

                return $out;
            }, []);

        return [
            'source_rows' => $source,
            'filed' => true,
            'imported' => $imported,
            'duplicate' => $duplicate,
            'failed' => $failed,
            'rolled_back' => $rolled,
            // Rows of the file that no row of the import accounts for; null when the file was never counted.
            'unmatched' => $source === null ? null : max((int) $source - $accounted, 0),
            'matches' => $source === null ? null : ((int) $source === $accounted),
            'failed_by_reason' => $reasons,
            'refused_in_analysis' => $refused,
        ];
    }

    /** Put the leads this import created out of the workspace again (recoverable: soft-deleted), and the registrations it added to existing ones. */
    public function rollback(Import $import): int
    {
        return DB::transaction(function () use ($import) {
            $rows = ImportRow::query()->where('import_id', $import->id)->get();
            $created = $rows->where('status', 'imported')->pluck('lead_id')->filter()->all();
            $repeated = $rows->where('status', 'duplicate')->pluck('lead_id')->filter()->all();

            $removed = $created === [] ? 0 : Lead::query()->whereIn('id', $created)->get()->each->delete()->count();

            // Registrations this import added to people who were already known: only inside the window it ran, only its own source.
            if ($repeated !== [] && $import->approved_at !== null) {
                LeadSourceEvent::query()
                    ->whereIn('lead_id', $repeated)->where('provider', 'csv_import')
                    ->where('created_at', '>=', $import->approved_at)
                    ->where('created_at', '<=', ($import->completed_at ?? now())->copy()->addMinute())
                    ->delete();
            }

            ImportRow::query()->where('import_id', $import->id)->whereIn('status', ['imported', 'duplicate'])->update(['status' => 'rolled_back']);
            $import->forceFill(['rolled_back_at' => now(), 'rolled_back_leads' => $removed])->save();

            return $removed;
        });
    }

    private function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }

        return $date->isFuture() ? null : $date;
    }
}
