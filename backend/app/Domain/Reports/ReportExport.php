<?php

namespace App\Domain\Reports;

use App\Support\CsvWriter;
use App\Support\XlsxWriter;

/**
 * A built report as a flat table a spreadsheet can use: one row per figure — section, item, figure, value.
 *
 * It writes only what {@see LiveReport::build()} (or a frozen snapshot of it) already returned, so every gate that
 * decided what a viewer may see — the money sections, the sections kept for the team, a platform filter — has
 * already been applied. Nothing here queries the database, so it cannot widen what a person may read.
 */
class ReportExport
{
    /** Keys of the payload that describe the report rather than hold figures. */
    private const SKIP = ['report', 'sections', 'withheld'];

    /** @return array<int,string> */
    public static function headings(string $locale): array
    {
        return str_starts_with($locale, 'ar') ? ['القسم', 'البند', 'المقياس', 'القيمة'] : ['Section', 'Item', 'Figure', 'Value'];
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return list<array{0:string,1:string,2:string,3:mixed}>
     */
    public static function rows(array $payload): array
    {
        $rows = [];

        foreach ($payload as $section => $value) {
            if (in_array($section, self::SKIP, true)) {
                continue;
            }

            if (! is_array($value)) {
                $rows[] = [$section, '', $section, self::cell($value)];

                continue;
            }

            if (array_is_list($value)) {
                foreach ($value as $i => $item) {
                    if (! is_array($item)) {
                        $rows[] = [$section, (string) ($i + 1), $section, self::cell($item)];

                        continue;
                    }
                    $label = (string) ($item['name'] ?? $item['label'] ?? $item['key'] ?? $item['date'] ?? $item['platform'] ?? ($i + 1));
                    foreach (self::flatten($item) as $metric => $cell) {
                        $rows[] = [$section, $label, $metric, $cell];
                    }
                }

                continue;
            }

            foreach (self::flatten($value) as $metric => $cell) {
                $rows[] = [$section, '', $metric, $cell];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  resource  $handle
     */
    public static function csv(array $payload, string $locale, $handle): int
    {
        $csv = CsvWriter::open($handle);
        $csv->writeRow(self::headings($locale));
        $rows = self::rows($payload);
        foreach ($rows as $row) {
            $csv->writeRow($row);
        }

        return count($rows);
    }

    /** @param  array<string,mixed>  $payload */
    public static function xlsx(array $payload, string $locale, string $path, string $title): int
    {
        $sheet = new XlsxWriter($path, $title, str_starts_with($locale, 'ar'));
        $sheet->writeRow(self::headings($locale));
        foreach (self::rows($payload) as $row) {
            $sheet->writeRow($row);
        }
        $sheet->close();

        return $sheet->rows();
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string,mixed>
     */
    private static function flatten(array $data, string $prefix = ''): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $out += self::flatten($value, $name);
            } else {
                $out[$name] = self::cell($value);
            }
        }

        return $out;
    }

    private static function cell(mixed $value): mixed
    {
        return is_bool($value) ? ($value ? 1 : 0) : $value;
    }
}
