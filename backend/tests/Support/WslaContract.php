<?php

namespace Tests\Support;

use App\Services\Whatsapp\Wsla\NormalizedWslaEvent;
use App\Services\Whatsapp\Wsla\SampleScrubber;
use App\Services\Whatsapp\Wsla\WslaParserRegistry;

/**
 * The rules a WSLA fixture and its parser must satisfy. Used by the contract test over tests/Fixtures/wsla and by the test of this
 * harness itself.
 *
 * A fixture is one JSON file:
 *   { "meta":   { "authenticated_source": true, "provided_by": "…", "captured_at": "…", "scrubbed": true },
 *     "payload": { …the delivery body, scrubbed… },
 *     "expect":  [ { "kind": "incoming_message", "provider_message_id": "…", … } ] }
 * `expect` lists the normalized events (NormalizedWslaEvent::toArray keys; only the keys given are compared).
 */
final class WslaContract
{
    public const DIR = __DIR__.'/../Fixtures/wsla';

    /** @return list<string> */
    public static function fixtureFiles(): array
    {
        return glob(self::DIR.'/*.json') ?: [];
    }

    /**
     * @param  array<string,mixed>  $fixture
     * @return list<string> problems; empty means the fixture and its parser agree
     */
    public static function problems(array $fixture, WslaParserRegistry $registry, bool $requireAuthenticated = true): array
    {
        $problems = [];
        $meta = $fixture['meta'] ?? [];

        if ($requireAuthenticated && ($meta['authenticated_source'] ?? false) !== true) {
            $problems[] = 'meta.authenticated_source must be true: a sample WSLA support (or a signed capture) did not provide is not a contract';
        }
        if (($meta['scrubbed'] ?? false) !== true) {
            $problems[] = 'meta.scrubbed must be true';
        }
        if (! is_array($fixture['payload'] ?? null) || ! is_array($fixture['expect'] ?? null)) {
            return [...$problems, 'a fixture needs "payload" and "expect"'];
        }

        foreach (SampleScrubber::leaks($fixture['payload']) as $leak) {
            $problems[] = "the payload still carries {$leak}: scrub it before committing";
        }

        if (! $registry->hasParsers()) {
            return [...$problems, 'a fixture exists but no parser is registered for it'];
        }

        $actual = array_map(fn (NormalizedWslaEvent $e) => $e->toArray(), $registry->parse($fixture['payload']));

        if (count($actual) !== count($fixture['expect'])) {
            return [...$problems, 'the parser produced '.count($actual).' events, the fixture expects '.count($fixture['expect'])];
        }

        foreach ($fixture['expect'] as $i => $expected) {
            foreach ($expected as $key => $value) {
                if (($actual[$i][$key] ?? null) !== $value) {
                    $problems[] = "event {$i}: {$key} is ".json_encode($actual[$i][$key] ?? null).', the fixture expects '.json_encode($value);
                }
            }
        }

        return $problems;
    }
}
