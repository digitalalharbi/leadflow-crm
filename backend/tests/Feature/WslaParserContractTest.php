<?php

namespace Tests\Feature;

use App\Services\Whatsapp\Wsla\WslaParserRegistry;
use Tests\Support\FakeWslaParser;
use Tests\Support\WslaContract;
use Tests\TestCase;

/**
 * The contract between WSLA's real webhook bodies and the one parser file that reads them.
 *
 * AWAITING_PROVIDER_APPROVAL: until an AUTHENTICATED sample (one WSLA support provided or confirmed) is placed in
 * tests/Fixtures/wsla/, the contract test below is SKIPPED, loudly, and not passed. A skipped contract is not a proven parser.
 * The harness's own rules are tested next to it with an invented, clearly-labelled body, so the day a real fixture arrives the
 * checking is already trusted.
 */
class WslaParserContractTest extends TestCase
{
    public function test_every_authenticated_fixture_parses_to_exactly_what_it_expects(): void
    {
        $files = WslaContract::fixtureFiles();

        if ($files === []) {
            $this->markTestSkipped('AWAITING_PROVIDER_APPROVAL: no authenticated WSLA sample in backend/tests/Fixtures/wsla yet. Request one from WSLA support (docs/WSLA.md), scrub it, add the file and its parser; this test then runs by itself.');
        }

        foreach ($files as $file) {
            $fixture = json_decode((string) file_get_contents($file), true);

            $this->assertIsArray($fixture, basename($file).' is not valid JSON');
            $this->assertSame([], WslaContract::problems($fixture, app(WslaParserRegistry::class)), basename($file));
        }
    }

    // ------------------------------------------------ the harness itself (an invented body, NOT WSLA's format)

    private function invented(array $over = []): array
    {
        return array_replace_recursive([
            'meta' => ['authenticated_source' => false, 'scrubbed' => true, 'note' => 'INVENTED for the harness test; not a WSLA sample'],
            'payload' => ['t_kind' => 'in', 't_id' => '[id:wamid.…:30]', 't_phone' => '[text:12]', 't_body' => '[text:5]'],
            'expect' => [['kind' => 'incoming_message', 'provider_message_id' => '[id:wamid.…:30]']],
        ], $over);
    }

    private function registry(): WslaParserRegistry
    {
        $registry = new WslaParserRegistry;
        $registry->register(new FakeWslaParser);

        return $registry;
    }

    public function test_the_harness_passes_a_fixture_its_parser_reads_correctly(): void
    {
        $this->assertSame([], WslaContract::problems($this->invented(), $this->registry(), requireAuthenticated: false));
    }

    public function test_the_harness_refuses_an_unauthenticated_sample_as_a_contract(): void
    {
        $problems = WslaContract::problems($this->invented(), $this->registry());

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('authenticated_source', $problems[0]);
    }

    public function test_the_harness_refuses_a_sample_that_still_carries_a_person(): void
    {
        $problems = WslaContract::problems($this->invented(['payload' => ['t_phone' => '966551234567', 't_body' => 'a@b.co']]), $this->registry(), false);

        $this->assertContains('the payload still carries phone_or_long_number: scrub it before committing', $problems);
        $this->assertContains('the payload still carries email: scrub it before committing', $problems);
    }

    public function test_the_harness_fails_when_the_parser_disagrees_or_does_not_exist(): void
    {
        $wrong = WslaContract::problems($this->invented(['expect' => [['kind' => 'status_event']]]), $this->registry(), false);
        $this->assertStringContainsString('kind is "incoming_message"', $wrong[0]);

        $none = WslaContract::problems($this->invented(), new WslaParserRegistry, false);
        $this->assertSame(['a fixture exists but no parser is registered for it'], $none);

        $count = WslaContract::problems($this->invented(['payload' => ['t_kind' => null], 'expect' => [[], []]]), $this->registry(), false);
        $this->assertNotSame([], $count);
    }

    public function test_the_shipped_registry_has_no_guessed_parser(): void
    {
        $this->assertSame([], WslaParserRegistry::PARSERS, 'a parser is added only with an authenticated fixture in tests/Fixtures/wsla');
        $this->assertFalse((new WslaParserRegistry)->hasParsers());
    }
}
