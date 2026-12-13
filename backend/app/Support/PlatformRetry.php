<?php

namespace App\Support;

use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A platform that answers "too many requests" or "not right now" is asked again, a little later, at most twice.
 *
 * Reads only: asking twice for a list is harmless, sending a write twice is not.
 */
class PlatformRetry
{
    public const HOSTS = [
        'graph.facebook.com', 'business-api.tiktok.com', 'adsapi.snapchat.com',
        'api.linkedin.com', 'sheets.googleapis.com',
    ];

    private const TIMES = 2;

    private const LONGEST_WAIT_MS = 10_000;

    public static function middleware(): callable
    {
        return Middleware::retry(
            fn (int $retries, RequestInterface $request, ?ResponseInterface $response = null) => $retries < self::TIMES
                && $request->getMethod() === 'GET'
                && in_array($request->getUri()->getHost(), self::HOSTS, true)
                && in_array($response?->getStatusCode(), [429, 502, 503], true),
            // What the platform asks for, when it says; otherwise a second, then two.
            fn (int $retries, ?ResponseInterface $response = null) => (int) min(
                self::LONGEST_WAIT_MS,
                max(1000 * $retries, 1000 * (int) ($response?->getHeaderLine('Retry-After') ?: 0)),
            ),
        );
    }
}
