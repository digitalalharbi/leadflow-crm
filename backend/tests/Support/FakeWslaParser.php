<?php

namespace Tests\Support;

use App\Services\Whatsapp\Wsla\NormalizedWslaEvent;
use App\Services\Whatsapp\Wsla\WslaEventKind;
use App\Services\Whatsapp\Wsla\WslaEventParser;

/**
 * A TEST-ONLY parser for a body shape INVENTED HERE so the pipeline can be exercised. It is not WSLA's format and says nothing
 * about it; it is never registered outside a test. Body: {"t_kind": "in|status|echo", "t_id": "...", "t_phone": "...", ...}.
 */
class FakeWslaParser implements WslaEventParser
{
    public function parse(array $payload): array
    {
        if (! isset($payload['t_kind'])) {
            return [];
        }

        $kind = match ($payload['t_kind']) {
            'in' => WslaEventKind::IncomingMessage,
            'status' => WslaEventKind::StatusEvent,
            'echo' => WslaEventKind::OutgoingEcho,
            default => WslaEventKind::Unknown,
        };

        return [new NormalizedWslaEvent(
            $kind,
            $payload['t_id'] ?? null,
            $payload['t_phone'] ?? null,
            $payload['t_body'] ?? null,
            $payload['t_type'] ?? 'text',
            $payload['t_status'] ?? null,
            $payload['t_fail_code'] ?? null,
            $payload['t_fail_reason'] ?? null,
            $payload['t_reply_to'] ?? null,
            $payload['t_referral'] ?? null,
            (bool) ($payload['t_test'] ?? false),
            $payload['t_at'] ?? null,
        )];
    }
}
