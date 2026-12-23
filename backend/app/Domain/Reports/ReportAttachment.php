<?php

namespace App\Domain\Reports;

use App\Models\ReportShare;
use Illuminate\Support\Str;

/**
 * The figures of a report as a file for a scheduled email.
 *
 * Built at send time, inside the report's own workspace, from the same payload a link holder reads: so the file can hold
 * nothing the link withholds, and a closed report yields no file. A report behind a password is never attached (the
 * password would be bypassed by an inbox), which the schedule refuses up front.
 */
class ReportAttachment
{
    public const FORMATS = ['csv', 'xlsx'];

    /** @return list<array{name:string,mime:string,data:string}> */
    public static function build(array $spec): array
    {
        $share = ReportShare::query()->find($spec['share_id'] ?? 0);
        $format = (string) ($spec['format'] ?? '');

        if ($share === null || $share->status() !== 'active' || $share->hasPassword() || ! in_array($format, self::FORMATS, true)) {
            return [];
        }

        $locale = (string) ($share->tenant?->settings?->locale ?? 'ar');
        $payload = $share->isSnapshot() && is_array($share->frozen_payload) ? $share->frozen_payload : app(LiveReport::class)->build($share);
        $name = (Str::slug($share->name) ?: 'report').'-'.now()->toDateString().'.'.$format;

        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'rep');
            ReportExport::xlsx($payload, $locale, $path, mb_substr($share->name, 0, 31));
            $data = (string) file_get_contents($path);
            @unlink($path);

            return [['name' => $name, 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'data' => $data]];
        }

        $out = fopen('php://temp', 'w+');
        ReportExport::csv($payload, $locale, $out);
        rewind($out);
        $data = (string) stream_get_contents($out);
        fclose($out);

        return [['name' => $name, 'mime' => 'text/csv', 'data' => $data]];
    }
}
