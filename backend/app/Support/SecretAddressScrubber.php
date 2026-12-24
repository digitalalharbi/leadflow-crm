<?php

namespace App\Support;

use Sentry\Event;
use Sentry\EventHint;

/**
 * Takes the secret out of any text that could carry our WSLA webhook address (`…/wsla/webhook/{integration}/{secret}`): an error
 * report, a transaction name, a log line. The secret IS the credential for that endpoint, so it must not travel to an error tracker
 * or sit in a log.
 */
final class SecretAddressScrubber
{
    private const PATTERN = '#(/wsla/webhook/)[^/\s?"\'\\\\]+(?:/[^/\s?"\'\\\\]+)?#i';

    public static function text(string $text): string
    {
        return preg_replace(self::PATTERN, '$1[redacted]', $text) ?? $text;
    }

    /** Sentry `before_send` / `before_send_transaction`. */
    public static function beforeSend(Event $event, ?EventHint $hint = null): Event
    {
        $request = $event->getRequest();

        foreach (['url', 'query_string'] as $key) {
            if (isset($request[$key]) && is_string($request[$key])) {
                $request[$key] = self::text($request[$key]);
            }
        }

        // Headers can repeat the address (Referer, Origin, forwarded URIs).
        foreach (['headers'] as $key) {
            if (isset($request[$key]) && is_array($request[$key])) {
                $request[$key] = array_map(fn ($v) => is_string($v) ? self::text($v) : (is_array($v) ? array_map(fn ($x) => is_string($x) ? self::text($x) : $x, $v) : $v), $request[$key]);
            }
        }

        $event->setRequest($request);

        if (($message = $event->getMessage()) !== null) {
            $event->setMessage(self::text($message), $event->getMessageParams());
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::text($exception->getValue()));
        }

        if (($name = $event->getTransaction()) !== null) {
            $event->setTransaction(self::text($name));
        }

        return $event;
    }
}
