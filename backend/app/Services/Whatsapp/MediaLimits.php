<?php

namespace App\Services\Whatsapp;

/**
 * What WhatsApp itself accepts as media, checked before a file is uploaded.
 *
 * These are Meta's published limits for the Cloud API (the official line WSLA fronts), kept here as the local
 * pre-check so a 40 MB video is refused with a sentence a person can act on instead of a provider error after the
 * upload. WSLA's own `GET media-limits` reply is not documented field by field, so it is shown to the admin as
 * received and never merged into these numbers.
 */
final class MediaLimits
{
    public const IMAGE = 'image';

    public const VIDEO = 'video';

    public const AUDIO = 'audio';

    public const DOCUMENT = 'document';

    /** @var array<string,array{bytes:int,mimes:list<string>}> */
    private const LIMITS = [
        self::IMAGE => ['bytes' => 5 * 1024 * 1024, 'mimes' => ['image/jpeg', 'image/png']],
        self::VIDEO => ['bytes' => 16 * 1024 * 1024, 'mimes' => ['video/mp4', 'video/3gpp']],
        self::AUDIO => ['bytes' => 16 * 1024 * 1024, 'mimes' => ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/amr', 'audio/ogg']],
        self::DOCUMENT => ['bytes' => 100 * 1024 * 1024, 'mimes' => [
            'application/pdf', 'text/plain',
            'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ]],
    ];

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_keys(self::LIMITS);
    }

    public static function limitFor(string $kind): ?int
    {
        return self::LIMITS[$kind]['bytes'] ?? null;
    }

    /** The WhatsApp media kind a mime type is sent as, or null when WhatsApp takes it as none. */
    public static function kindOf(?string $mime): ?string
    {
        $mime = strtolower(trim((string) $mime));

        foreach (self::LIMITS as $kind => $rule) {
            if (in_array($mime, $rule['mimes'], true)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * @return array{ok:true,kind:string}|array{ok:false,code:string,reason:string}
     */
    public static function check(?string $kind, ?string $mime, int $bytes): array
    {
        if ($kind === null || ! isset(self::LIMITS[$kind])) {
            return ['ok' => false, 'code' => 'media_unsupported_type', 'reason' => 'WhatsApp does not accept this file type. Send a PDF, JPEG/PNG image, MP4 video or an audio file.'];
        }

        if (! in_array(strtolower(trim((string) $mime)), self::LIMITS[$kind]['mimes'], true)) {
            return ['ok' => false, 'code' => 'media_unsupported_type', 'reason' => "This file type cannot be sent as {$kind} on WhatsApp."];
        }

        if ($bytes <= 0) {
            return ['ok' => false, 'code' => 'media_empty', 'reason' => 'The file is empty.'];
        }

        $max = self::LIMITS[$kind]['bytes'];

        if ($bytes > $max) {
            $mb = (int) round($max / 1048576);

            return ['ok' => false, 'code' => 'media_too_large', 'reason' => "The file is too large for WhatsApp: a {$kind} can be at most {$mb} MB."];
        }

        return ['ok' => true, 'kind' => $kind];
    }
}
