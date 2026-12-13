<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class APlatformThatSaysSlowDownIsAskedAgainTest extends TestCase
{
    public function test_a_read_refused_for_volume_is_asked_again(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()->push('', 429)->push(['data' => []], 200)]);

        $this->assertSame(200, Http::get('https://graph.facebook.com/v21.0/F1/leads')->status());
        Http::assertSentCount(2);
    }

    public function test_it_stops_asking_and_never_repeats_a_write_or_a_stranger(): void
    {
        Http::fake(['*' => Http::response('', 429)]);

        $this->assertSame(429, Http::get('https://graph.facebook.com/v21.0/me')->status());
        Http::assertSentCount(3);

        Http::post('https://graph.facebook.com/v21.0/act_1/campaigns');
        Http::get('https://example.com/anything');
        Http::assertSentCount(5);
    }
}
