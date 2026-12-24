<?php

namespace App\Services\Whatsapp;

use App\DataTransferObjects\SentMessage;
use App\Models\Integration;

/**
 * A provider that can send an image, a video or an audio file, not only a document.
 *
 * Separate from the base interface on purpose: only a provider whose API documents those endpoints implements it, so
 * a workspace on a provider without them is told so instead of being sent a half-working path.
 */
interface SendsMedia
{
    /** @param  string  $kind  one of MediaLimits::IMAGE, VIDEO, AUDIO, DOCUMENT */
    public function sendMedia(
        Integration $integration,
        string $toPhone,
        string $kind,
        string $contents,
        string $mime,
        string $filename,
        ?string $caption = null,
    ): SentMessage;
}
