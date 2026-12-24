<?php

namespace App\Services\Whatsapp\Wsla;

/**
 * The parsers that may read a WSLA delivery. TODAY THERE ARE NONE, ON PURPOSE: WSLA has not documented (or sent us an
 * authenticated example of) its webhook body, so every delivery is quarantined as `unknown` and nothing is mapped to a person.
 *
 * When a real sample exists, one class implementing WslaEventParser is added to `PARSERS` and nothing else changes.
 */
class WslaParserRegistry
{
    /** @var list<class-string<WslaEventParser>> */
    public const PARSERS = [];

    /** @var list<WslaEventParser> */
    private array $extra = [];

    /** Used by tests (a fake parser) and by nothing in production code. */
    public function register(WslaEventParser $parser): void
    {
        $this->extra[] = $parser;
    }

    public function flush(): void
    {
        $this->extra = [];
    }

    /** @return list<WslaEventParser> */
    public function parsers(): array
    {
        return [...array_map(fn (string $class) => app($class), self::PARSERS), ...$this->extra];
    }

    public function hasParsers(): bool
    {
        return $this->parsers() !== [];
    }

    /**
     * The normalized events of a delivery, or one `Unknown` when no parser recognised it. A parser that throws is treated as
     * not recognising the body: a bad parser must never turn a delivery into a 500 (WSLA's retries are undocumented).
     *
     * @param  array<string,mixed>  $payload
     * @return list<NormalizedWslaEvent>
     */
    public function parse(array $payload): array
    {
        foreach ($this->parsers() as $parser) {
            try {
                $events = array_values(array_filter($parser->parse($payload), fn ($e) => $e instanceof NormalizedWslaEvent));
            } catch (\Throwable $e) {
                report($e);

                continue;
            }

            if ($events !== []) {
                return $events;
            }
        }

        return [NormalizedWslaEvent::unknown()];
    }
}
