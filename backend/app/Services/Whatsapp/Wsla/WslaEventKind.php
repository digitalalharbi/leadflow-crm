<?php

namespace App\Services\Whatsapp\Wsla;

/**
 * What a WSLA delivery IS, once a parser has understood it. `Unknown` is a real answer: it is quarantined, never mapped to the
 * nearest-looking kind, because a guess here writes a stranger's words into a customer's record.
 */
enum WslaEventKind: string
{
    /** A customer wrote to us. The only kind that can be a reply. */
    case IncomingMessage = 'incoming_message';
    /** A delivery receipt for something we sent (sent, delivered, read, failed). Never a reply. */
    case StatusEvent = 'status_event';
    /** A message WE sent, echoed back (typed in WSLA's own panel, or ours returning). Never a reply. */
    case OutgoingEcho = 'outgoing_echo';
    case Unknown = 'unknown';
}
