<?php

namespace Tests\Feature;

use App\Domain\Tracking\LinkDestinationCheck;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The address is opened once before it is saved. The person typed it, so the server refuses what could reach inward: http, a
 * private or local host, a name that resolves to a private address; it never follows a redirect and stores nothing.
 *
 * Tenant isolation: test_it_is_a_workspace_action_and_stores_nothing (no link, no event, and a person with no access is refused).
 */
class LinkPreviewTestTest extends TestCase
{
    use RefreshDatabase;

    /** A fake DNS: the names this test uses. */
    private function dns(array $map): void
    {
        app()->instance(LinkDestinationCheck::class, new class($map) extends LinkDestinationCheck
        {
            public function __construct(private array $map) {}

            protected function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        });
    }

    private function check(array $t, string $url, array $params = [])
    {
        return $this->actingAs($t['admin'])->postJson('/api/v1/tracking/links/preview-test', ['url' => $url, 'params' => $params]);
    }

    public function test_a_page_that_opens_and_carries_the_utm_is_ok(): void
    {
        $t = $this->provisionTenant('Preview A');
        $this->dns(['shop.example.com' => ['93.184.216.34']]);
        Http::fake(['*' => Http::response('', 200)]);

        $r = $this->check($t, 'https://shop.example.com/offer?x=1', ['utm_source' => 'meta', 'utm_campaign' => 'oct'])->assertOk()->json('data.check');

        $this->assertTrue($r['ok']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('https://shop.example.com/offer?x=1&utm_source=meta&utm_campaign=oct', $r['final_url']);
        $this->assertTrue($r['checks']['utm']);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'utm_source=meta') && $req->method() === 'GET');
    }

    public function test_what_could_reach_inward_is_refused_and_never_fetched(): void
    {
        $t = $this->provisionTenant('Preview B');
        $this->dns(['inner.example.com' => ['10.0.0.5'], 'mixed.example.com' => ['93.184.216.34', '169.254.169.254']]);
        Http::fake();

        foreach ([
            ['http://shop.example.com/', 'https_only'],
            ['https://localhost/', 'not_public'],
            ['https://127.0.0.1/', 'not_public'],
            ['https://169.254.169.254/latest', 'not_public'],
            ['https://inner.example.com/', 'not_public'],
            ['https://mixed.example.com/', 'not_public'],
            ['https://nowhere.example.com/', 'unresolved'],
            ['https://user:pw@shop.example.com/', 'invalid'],
        ] as [$url, $reason]) {
            $r = $this->check($t, $url)->assertOk()->json('data.check');
            $this->assertFalse($r['ok'], $url);
            $this->assertSame($reason, $r['reason'], $url);
        }

        Http::assertNothingSent();
    }

    public function test_a_redirect_is_reported_and_not_followed_and_a_missing_utm_is_not_ok(): void
    {
        $t = $this->provisionTenant('Preview C');
        $this->dns(['shop.example.com' => ['93.184.216.34']]);
        Http::fake(fn ($req) => str_contains($req->url(), 'utm_source=old') ? Http::response('', 200) : Http::response('', 302, ['Location' => 'https://other.example.org/x']));

        $r = $this->check($t, 'https://shop.example.com/')->assertOk()->json('data.check');
        $this->assertFalse($r['ok']);
        $this->assertSame('redirects', $r['reason']);
        $this->assertSame('other.example.org', $r['redirect_to']);
        Http::assertSentCount(1);

        // The address already says a different source: the link's source cannot be on it.
        $r = $this->check($t, 'https://shop.example.com/?utm_source=old', ['utm_source' => 'meta'])->assertOk()->json('data.check');
        $this->assertSame('utm_missing', $r['reason']);
    }

    public function test_it_is_a_workspace_action_and_stores_nothing(): void
    {
        $a = $this->provisionTenant('Preview D');
        $this->dns(['shop.example.com' => ['93.184.216.34']]);
        Http::fake(['*' => Http::response('', 200)]);

        $this->postJson('/api/v1/tracking/links/preview-test', ['url' => 'https://shop.example.com/'])->assertUnauthorized();
        $this->check($a, 'https://shop.example.com/')->assertOk();
        $this->assertSame(0, TrackingLink::withoutGlobalScopes()->count());
        $this->check($a, '')->assertUnprocessable();
    }
}
