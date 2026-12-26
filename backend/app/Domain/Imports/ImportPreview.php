<?php

namespace App\Domain\Imports;

use App\DataTransferObjects\IncomingLead;
use App\Enums\IntegrationProvider;
use App\Models\Import;
use App\Models\Tenant;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Support\Facades\Storage;

/**
 * The answer to "what will this file do?" before it does anything: how many people are new, how many are already known (or repeat
 * inside the file), how many rows cannot be taken and why. Reads the uploaded file and the workspace's own leads, writes nothing,
 * keeps no row of the file. Failures are listed by row number and a reason code, never by the person's name or number.
 */
class ImportPreview
{
    /** Failed rows listed individually; the counts are always complete. */
    public const SAMPLE = 20;

    public function __construct(private LeadIngestionService $ingestion) {}

    /**
     * @param  array<string,string>  $mapping  header => target field
     * @param  array<string,mixed>  $defaults
     * @return array{total:int,new:int,duplicates:int,in_file_duplicates:int,failed:int,reasons:array<string,int>,failed_rows:list<array{row:int,reason:string}>}
     */
    public function read(Import $import, Tenant $tenant, array $mapping, array $defaults = []): array
    {
        $path = $import->getRawOriginal('path');
        abort_unless(Storage::exists($path), 410, 'The uploaded file is no longer available.');

        $handle = fopen(Storage::path($path), 'r');
        $headers = fgetcsv($handle) ?: [];

        if (isset($headers[0])) {
            $headers[0] = preg_replace('/^\x{FEFF}/u', '', $headers[0]);
        }

        $out = ['total' => 0, 'new' => 0, 'duplicates' => 0, 'in_file_duplicates' => 0, 'failed' => 0, 'reasons' => [], 'failed_rows' => []];
        $seen = [];
        $row = 1;

        while (($cells = fgetcsv($handle)) !== false) {
            $row++;
            $out['total']++;
            $raw = array_combine($headers, array_pad(array_slice($cells, 0, count($headers)), count($headers), null));
            $mapped = $defaults;

            foreach ($mapping as $header => $target) {
                if (array_key_exists($header, $raw) && $raw[$header] !== null && $raw[$header] !== '') {
                    $mapped[$target] = trim((string) $raw[$header]);
                }
            }

            $verdict = $this->ingestion->classify($tenant, IncomingLead::fromArray(IntegrationProvider::CsvImport, $mapped, $raw));

            if ($verdict['outcome'] === 'failed') {
                $out['failed']++;
                $out['reasons'][$verdict['reason']] = ($out['reasons'][$verdict['reason']] ?? 0) + 1;
                count($out['failed_rows']) < self::SAMPLE && $out['failed_rows'][] = ['row' => $row, 'reason' => $verdict['reason']];

                continue;
            }

            // The second appearance of one person inside the file is a repeat, whether or not the workspace knew them before.
            if ($verdict['key'] !== null && isset($seen[$verdict['key']])) {
                $out['in_file_duplicates']++;

                continue;
            }
            $verdict['key'] !== null && $seen[$verdict['key']] = true;

            $verdict['outcome'] === 'duplicate' ? $out['duplicates']++ : $out['new']++;
        }

        fclose($handle);

        return $out;
    }
}
