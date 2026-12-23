<?php

namespace Tests\Feature;

use App\Domain\Campaigns\AdOAuth;
use App\Enums\IntegrationProvider;
use App\Events\LeadCreated;
use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Services\Integrations\ApprovedCredentials;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\RateLimited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the pull providers ask for: every page, only since the last read, and a patient answer to "slow down".
 * Fake responses only; no platform is contacted.
 */
class PullPaginationAndWindowTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class]);
        $this->t = $this->provisionTenant('Paging Co');
    }

    private function integration(string $provider, array $credentials, ?\DateTimeInterface $syncedAt = null, array $config = []): Integration
    {
        return $this->asTenant($this->t['tenant'], fn () => Integration::create([
            'provider' => $provider, 'name' => 'مصدر', 'status' => 'connected', 'is_active' => true,
            'credentials' => $credentials, 'config' => $config, 'last_synced_at' => $syncedAt,
        ]));
    }

    /** An unsaved integration: all a provider's `fetch()` reads is its credentials, config and last read. */
    private function source(string $provider, array $credentials, ?\DateTimeInterface $syncedAt = null, array $config = []): Integration
    {
        return (new Integration)->forceFill(['provider' => $provider, 'credentials' => $credentials, 'config' => $config, 'last_synced_at' => $syncedAt]);
    }

    private function provider(string $key)
    {
        return app(ProviderRegistry::class)->get(IntegrationProvider::from($key));
    }

    private const SNAP = ['access_token' => 'tok', 'ad_account_id' => 'acc'];

    private const TIKTOK = ['access_token' => 'tok', 'advertiser_id' => 'adv'];

    public function test_snapchat_follows_its_own_cursor_to_the_last_page(): void
    {
        Http::fake([
            'adsapi.snapchat.com/v1/adaccounts/acc/leads*' => Http::sequence()
                ->push(['leads' => [['lead' => ['lead_id' => 's1']]], 'paging' => ['next_link' => 'https://adsapi.snapchat.com/v1/adaccounts/acc/leads?cursor=c2']])
                ->push(['leads' => [['lead' => ['lead_id' => 's2']]], 'paging' => ['next_link' => 'https://adsapi.snapchat.com/v1/adaccounts/acc/leads?cursor=c3']])
                ->push(['leads' => [['lead' => ['lead_id' => 's3']]]]),
        ]);
        // Already read once, so more than the first page is wanted.
        $integration = $this->source('snapchat', self::SNAP, now()->subHour());

        $provider = $this->provider('snapchat');
        $rows = $provider->fetch($integration);

        $this->assertSame(['s1', 's2', 's3'], array_column($rows, 'lead_id'));
        $this->assertSame(3, $provider->lastStats()['pages']);
    }

    public function test_a_source_never_read_takes_one_page_and_history_takes_more(): void
    {
        $link = ['leads' => [['lead_id' => 'x']], 'paging' => ['next_link' => 'https://adsapi.snapchat.com/v1/adaccounts/acc/leads?cursor=n']];
        Http::fake(['adsapi.snapchat.com/*' => Http::response($link)]);

        $provider = $this->provider('snapchat');
        $provider->fetch($this->source('snapchat', self::SNAP));
        $this->assertSame(1, $provider->lastStats()['pages']);

        $provider->fetch($this->source('snapchat', self::SNAP, null, ['all_history' => true]));
        $this->assertSame(50, $provider->lastStats()['pages']);
    }

    public function test_a_next_link_on_another_host_is_never_followed_and_never_gets_the_token(): void
    {
        Http::fake([
            'adsapi.snapchat.com/*' => Http::response(['leads' => [['lead_id' => 'a']], 'paging' => ['next_link' => 'https://evil.example/steal?cursor=1']]),
            'evil.example/*' => Http::response(['leads' => [['lead_id' => 'b']]]),
        ]);

        $rows = $this->provider('snapchat')->fetch($this->source('snapchat', self::SNAP, now()->subHour()));

        $this->assertSame(['a'], array_column($rows, 'lead_id'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'evil.example'));
    }

    public function test_rows_older_than_the_window_since_the_last_read_are_left_behind(): void
    {
        $old = now()->subDays(20)->getTimestamp() * 1000;
        $recent = now()->subHours(2)->getTimestamp() * 1000;
        Http::fake(['adsapi.snapchat.com/*' => Http::response(['leads' => [
            ['lead_id' => 'old', 'create_time' => $old],
            ['lead_id' => 'new', 'create_time' => $recent],
            ['lead_id' => 'undated'],
        ]])]);

        $rows = $this->provider('snapchat')->fetch($this->source('snapchat', self::SNAP, now()->subHour()));

        $this->assertSame(['new', 'undated'], array_column($rows, 'lead_id'), 'an unreadable time keeps the row rather than losing a lead');

        // A history request reads everything.
        $all = $this->provider('snapchat')->fetch($this->source('snapchat', self::SNAP, now()->subHour(), ['all_history' => true]));
        $this->assertCount(3, $all);
    }

    public function test_tiktok_reads_every_page_its_reply_announces(): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::sequence()
            ->push(['code' => 0, 'data' => ['list' => [['lead_id' => 't1']], 'page_info' => ['page' => 1, 'total_page' => 2]]])
            ->push(['code' => 0, 'data' => ['list' => [['lead_id' => 't2']], 'page_info' => ['page' => 2, 'total_page' => 2]]]),
        ]);

        $provider = $this->provider('tiktok');
        $rows = $provider->fetch($this->source('tiktok', self::TIKTOK, now()->subHour()));

        $this->assertSame(['t1', 't2'], array_column($rows, 'lead_id'));
        $this->assertSame(2, $provider->lastStats()['pages']);
        Http::assertSent(fn ($request) => ($request['page'] ?? null) === 2 && ($request['page_size'] ?? null) === 100);
    }

    public function test_a_tiktok_reply_without_page_info_is_one_page(): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [['lead_id' => 't1']]]])]);

        $provider = $this->provider('tiktok');
        $rows = $provider->fetch($this->source('tiktok', self::TIKTOK, now()->subHour()));

        $this->assertCount(1, $rows);
        $this->assertSame(1, $provider->lastStats()['pages']);
    }

    public function test_a_429_carries_how_long_the_platform_asked_us_to_wait(): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::response('slow down', 429, ['Retry-After' => '1800'])]);

        try {
            $this->provider('tiktok')->fetch($this->source('tiktok', self::TIKTOK));
            $this->fail('A 429 must stop the read.');
        } catch (RateLimited $e) {
            $this->assertSame(1800, $e->retryAfterSeconds);
            $this->assertStringContainsString('429', $e->getMessage());
        }
    }

    public function test_the_puller_waits_at_least_as_long_as_the_platform_asked(): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::response('slow down', 429, ['Retry-After' => '3600'])]);
        $integration = $this->integration('tiktok', self::TIKTOK);

        $result = app(LeadPuller::class)->pull($this->t['tenant'], $integration);

        $this->assertNotNull($result['error']);
        $fresh = Integration::withoutGlobalScopes()->find($integration->id);
        $this->assertTrue($fresh->next_attempt_at->gte(now()->addMinutes(59)), 'the platform said an hour; the first back-off alone would be five minutes');
        $this->assertNotSame(Integration::ERROR, $fresh->status, 'being throttled is not a refused credential');
    }

    public function test_a_dead_meta_token_reads_as_reconnect(): void
    {
        $meta = $this->source('meta', ['access_token' => 'tok'], now()->subHour(), ['form_id' => 'f1']);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'expired']], 400)]);

        try {
            $this->provider('meta')->fetch($meta);
            $this->fail('A refused token must stop the read.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
        }
    }

    public function test_a_throttled_meta_app_reads_as_wait(): void
    {
        $meta = $this->source('meta', ['access_token' => 'tok'], now()->subHour(), ['form_id' => 'f1']);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 613]], 400)]);

        $this->expectException(RateLimited::class);
        $this->provider('meta')->fetch($meta);
    }

    public function test_meta_asks_only_for_what_arrived_since_the_last_read_and_counts_pages(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['data' => [['id' => 'm1']], 'paging' => ['next' => 'https://graph.facebook.com/v21.0/f1/leads?after=2']])
            ->push(['data' => [['id' => 'm2']]]),
        ]);
        $synced = now()->subHours(5);
        $meta = $this->source('meta', ['access_token' => 'tok'], $synced, ['form_id' => 'f1']);

        $provider = $this->provider('meta');
        $rows = $provider->fetch($meta);

        $this->assertCount(2, $rows);
        $this->assertSame(2, $provider->lastStats()['pages']);
        Http::assertSent(function ($request) use ($synced) {
            $filter = json_decode((string) ($request['filtering'] ?? '[]'), true);

            return $filter === [] || ($filter[0]['value'] ?? null) === $synced->copy()->subDays(3)->getTimestamp();
        });
    }

    public function test_a_refused_borrowed_token_is_refreshed_once_before_the_source_is_called_refused(): void
    {
        Http::fake(['adsapi.snapchat.com/*' => Http::sequence()
            ->push('no', 401)
            ->push(['leads' => [['lead_id' => 'after-refresh', 'phone' => '0551230099', 'name' => 'سعد']]]),
        ]);
        $integration = $this->integration('snapchat', self::SNAP, now()->subHour(), ['via' => 'ads']);

        $approved = new class(app(AdOAuth::class)) extends ApprovedCredentials
        {
            public int $forgotten = 0;

            public function borrows(Integration $integration): bool
            {
                return true;
            }

            public function forget(Integration $integration): void
            {
                $this->forgotten++;
            }

            public function resolved(Integration $integration): Integration
            {
                return $integration;
            }
        };
        $this->app->instance(ApprovedCredentials::class, $approved);

        $result = app(LeadPuller::class)->pull($this->t['tenant'], $integration);

        $this->assertNull($result['error']);
        $this->assertSame(1, $approved->forgotten);
        $this->assertSame(1, $result['fetched']);
    }

    public function test_a_pull_that_read_pages_and_took_rows_records_them_in_its_history(): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [
            ['lead_id' => 'h1', 'name' => 'نورة', 'phone_number' => '0551110001'],
            ['lead_id' => 'h2', 'name' => 'سعد', 'phone_number' => '0551110002'],
        ], 'page_info' => ['total_page' => 1]]])]);
        $synced = now()->subHours(3);
        $integration = $this->integration('tiktok', self::TIKTOK, $synced);

        $result = app(LeadPuller::class)->pull($this->t['tenant'], $integration);
        $this->assertSame(2, $result['created']);
        $second = app(LeadPuller::class)->pull($this->t['tenant'], Integration::withoutGlobalScopes()->find($integration->id));
        $this->assertSame(2, $second['skipped']);

        $run = IntegrationSyncRun::withoutGlobalScopes()->where('integration_id', $integration->id)->orderBy('id')->first();
        $this->assertSame(2, $run->created);
        $this->assertSame(1, $run->pages);
        $this->assertSame($synced->copy()->subDays(3)->getTimestamp(), $run->window_from->getTimestamp());
    }
}
