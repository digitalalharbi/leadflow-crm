<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * A GitHub delivery to a key that is not a real one answers the same whatever the key looks like: a uuid-shaped invented
 * key and a key of any other shape both get 401 "Invalid endpoint or signature." (a probe cannot tell them apart, and a
 * malformed key never reaches the uuid column and never leaves the request in a database error).
 */
class GitHubWebhookMalformedKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_invented_key_gets_the_same_401(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $a = $this->provisionTenant('Hook A');

        $answers = [];
        foreach ([str()->uuid()->toString(), $a['tenant']->slug, 'not-a-uuid', str_repeat('x', 200)] as $key) {
            $res = $this->postJson("/api/v1/integrations/github/webhook/{$key}", ['zen' => 'x'], ['X-GitHub-Delivery' => 'd1', 'X-GitHub-Event' => 'ping']);
            $answers[] = [$res->getStatusCode(), $res->getContent()];
        }

        $this->assertSame(401, $answers[0][0]);
        $this->assertCount(1, array_unique(array_map('json_encode', $answers)), 'one answer for every invented key');
    }
}
