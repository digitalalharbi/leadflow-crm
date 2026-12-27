<?php

namespace Tests\Unit;

use App\Support\PersonalTextScrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PersonalTextScrubberTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function phones(): array
    {
        return ['local' => ['0512345678'], 'bare' => ['512345678'], 'country' => ['966512345678'], 'plus spaced' => ['+966 51 234 5678'], 'arabic digits' => ['٠٥١٢٣٤٥٦٧٨'], 'double zero' => ['00966512345678'], 'hyphens' => ['051-234-5678']];
    }

    #[DataProvider('phones')]
    public function test_a_phone_in_any_accepted_form_is_masked(string $phone): void
    {
        $this->assertSame('حملة '.PersonalTextScrubber::MASK.' صيف', PersonalTextScrubber::text("حملة {$phone} صيف"));
    }

    public function test_an_email_is_masked(): void
    {
        $this->assertSame('x '.PersonalTextScrubber::MASK.' y', PersonalTextScrubber::text('x a.b+c@example.org y'));
    }

    public function test_dates_ids_and_plain_numbers_are_left_alone(): void
    {
        foreach (['2026-12-20', '2026-12-20T22:43:30+00:00', '2026-12-20 2026-12-26', 'Campaign 2026 Q4', 'order 1234567', '40.5%', 'c-123456789'] as $text) {
            $this->assertSame($text, PersonalTextScrubber::text($text), $text);
        }
    }

    public function test_it_walks_nested_payloads_and_keeps_non_strings(): void
    {
        $this->assertSame(['a' => ['n' => 5, 'b' => null, 'c' => 'x '.PersonalTextScrubber::MASK]], PersonalTextScrubber::payload(['a' => ['n' => 5, 'b' => null, 'c' => 'x 0512345678']]));
    }
}
