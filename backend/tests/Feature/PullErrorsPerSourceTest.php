<?php

namespace Tests\Feature;

use App\Domain\Integrations\SyncHealthBoard;
use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What a pull does when the source does not answer the way it should, for every source that is read by the schedule
 * (Meta, TikTok, LinkedIn, X), with replies faked and two workspaces: the one with the bad answer, and one beside it
 * that must not notice.
 *
 * Snapchat and Google Ads are not in this list on purpose: Snapchat delivers by webhook (no list to read), and the
 * Google Ads pull is an opt-in that lives in its own change.
 *
 * The reply depends on the workspace's token: "revoked" is refused, "throttled" is told to wait, "broken" is a server
 * error and anything else is a source that works.
 */
class PullErrorsPerSourceTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCES = [['meta'], ['tiktok'], ['linkedin'], ['x']];

    private array $a;

    private array $b;

    /** @var Closure(Request):mixed */
    private Closure $answer;

    private array $phones = [];

    private bool $recover = false;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        Http::preventStrayRequests();
        $this->a = $this->provisionTenant('Pull Alpha');
        $this->b = $this->provisionTenant('Pull Beta');
        $this->phones = array_map(fn ($i) => '05510'.sprintf('%05d', $i), range(1, 4));
        $this->answer = fn () => Http::response('unset', 500);
        Http::fake(['*' => fn (Request $r) => ($this->answer)($r)]);
    }

    // ------------------------------------------------------------ the sources, as the fake plays them

    private function make(string $src, array $t, string $tag, bool $twoForms = false): Integration
    {
        $base = ['provider' => $src, 'name' => strtoupper($src), 'status' => Integration::CONNECTED, 'is_active' => true, 'last_synced_at' => now()->subHour()];
        $spec = match ($src) {
            'meta' => ['credentials' => ['access_token' => "user-$tag", 'page_tokens' => ['p1' => "pt-$tag"]], 'config' => []],
            'tiktok' => ['credentials' => ['access_token' => "tt-$tag", 'advertiser_id' => '1'], 'config' => ['page_id' => '2']],
            'linkedin' => ['credentials' => ['access_token' => "li-$tag", 'account_id' => '5001'], 'config' => []],
            'x' => ['credentials' => ['consumer_key' => "ck-$tag", 'consumer_secret' => 'cs', 'access_token' => "at-$tag", 'access_token_secret' => 'ats', 'account_id' => 'acct1'],
                'config' => ['x_exports' => ['f1' => ['id' => 'j1', 'end' => time()]] + ($twoForms ? ['f2' => ['id' => 'j2', 'end' => time()]] : [])]],
        };

        return $this->asTenant($t['tenant'], fn () => Integration::create($base + $spec));
    }

    /**
     * @param  array{failTail?:bool, recover?:bool, phones?:array<int,string>}  $o
     */
    private function responder(string $src, array $o = []): Closure
    {
        $phones = $o['phones'] ?? $this->phones;
        $failTail = $o['failTail'] ?? false;
        $this->recover = $o['recover'] ?? false;

        return function (Request $r) use ($src, $phones, $failTail) {
            $headers = json_encode($r->headers());
            $url = urldecode($r->url());

            if (str_contains($headers, 'revoked')) {
                return match ($src) {
                    'meta' => Http::response(['error' => ['code' => 190, 'message' => 'Session expired']], 400),
                    'tiktok' => Http::response(['code' => 40105, 'message' => 'Access token expired'], 200),
                    default => Http::response(['message' => 'revoked'], 401),
                };
            }

            if (str_contains($headers, 'throttled')) {
                return Http::response(['message' => 'slow down'], 429, ['Retry-After' => '3600']);
            }

            if (str_contains($headers, 'broken')) {
                return Http::response('boom', 500);
            }

            return match ($src) {
                'meta' => $this->metaAnswer($url, $phones, $failTail),
                'tiktok' => $this->tiktokAnswer($r, $phones, $failTail),
                'linkedin' => $this->linkedinAnswer($url, $phones, $failTail),
                'x' => $this->xAnswer($r, $url, $phones, $failTail),
            };
        };
    }

    private function metaAnswer(string $url, array $phones, bool $failTail)
    {
        if (str_contains($url, '/leadgen_forms')) {
            return Http::response(['data' => [['id' => 'f1', 'name' => 'One']] + ($failTail ? [1 => ['id' => 'f2', 'name' => 'Two']] : [])]);
        }

        if (str_contains($url, '/f2/leads')) {
            return Http::response('boom', 500);
        }

        $rows = fn (array $p) => array_map(fn ($n) => ['id' => 'm-'.$n, 'created_time' => now()->toIso8601String(), 'full_name' => 'عميل', 'phone_number' => $n], $p);
        $mine = $failTail ? array_slice($phones, 0, 2) : $phones;

        return Http::response(['data' => $rows($mine)]);
    }

    private function tiktokAnswer(Request $r, array $phones, bool $failTail)
    {
        $page = (int) ($r['page'] ?? 1);
        $chunks = array_chunk($phones, 2);

        if ($failTail && $page > 1) {
            return Http::response('boom', 500);
        }

        $list = array_map(fn ($n) => ['lead_id' => 't-'.$n, 'create_time' => now()->timestamp, 'full_name' => 'عميل', 'phone' => $n], $chunks[$page - 1] ?? []);

        return Http::response(['code' => 0, 'data' => ['list' => $list, 'page_info' => ['page' => $page, 'total_page' => count($chunks) ?: 1]]]);
    }

    private function linkedinAnswer(string $url, array $phones, bool $failTail)
    {
        if (str_contains($url, '/leadForms/')) {
            return Http::response(['questions' => [['questionId' => 11, 'predefinedField' => 'FIRST_NAME'], ['questionId' => 12, 'predefinedField' => 'PHONE_NUMBER']]]);
        }

        preg_match('/&start=(\d+)/', $url, $m);
        $start = (int) ($m[1] ?? 0);

        if ($failTail && $start > 0) {
            return Http::response('boom', 500);
        }

        $page = array_slice($phones, $start, 100);

        return Http::response(['elements' => array_map(fn ($n) => [
            'id' => 'li-'.$n, 'submittedAt' => now()->getTimestampMs(), 'leadType' => 'SPONSORED',
            'versionedLeadGenFormUrn' => 'urn:li:versionedLeadGenForm:(urn:li:leadGenForm:3162,1)',
            'formResponse' => ['answers' => [
                ['questionId' => 11, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Nora']]],
                ['questionId' => 12, 'answerDetails' => ['textQuestionAnswer' => ['answer' => $n]]],
            ]],
        ], $page)]);
    }

    private function xAnswer(Request $r, string $url, array $phones, bool $failTail)
    {
        if (str_contains($url, '/lead_forms')) {
            return Http::response(['data' => [['id' => 'f1']] + ($failTail || $this->recover ? [1 => ['id' => 'f2']] : [])]);
        }

        $rows = fn (array $p) => array_map(fn ($n) => ['FULL_NAME' => 'عميل', 'PHONE_NUMBER' => $n], $p);

        if (str_contains($url, '/exports/j2/download')) {
            return Http::response($rows(array_slice($phones, 2)));
        }

        if (str_contains($url, '/exports/j2')) {
            return $this->recover ? Http::response(['data' => ['status' => 'COMPLETED']]) : Http::response('boom', 500);
        }

        if (str_contains($url, '/exports/j1/download')) {
            return Http::response($rows($failTail || $this->recover ? array_slice($phones, 0, 2) : $phones));
        }

        if (str_contains($url, '/exports/j1')) {
            return Http::response(['data' => ['status' => 'COMPLETED']]);
        }

        return Http::response(['data' => ['id' => 'j1']]);
    }

    // ------------------------------------------------------------ reading what happened

    private function pull(array $t, Integration $i): array
    {
        return $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $i->fresh()));
    }

    private function leads(array $t): int
    {
        return Lead::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->count();
    }

    private function board(array $t, string $src): array
    {
        $board = $this->asTenant($t['tenant'], fn () => app(SyncHealthBoard::class)->build());

        return collect($board['sources'])->firstWhere('provider', $src);
    }

    private function sent(): int
    {
        return Http::recorded()->count();
    }

    private function schedule(array $t): void
    {
        $this->artisan('leadflow:pull-leads', ['--tenant' => $t['tenant']->slug]);
    }

    // ------------------------------------------------------------ the tests

    /** @dataProvider sources */
    public function test_a_refused_token_reads_reconnect_and_the_schedule_does_not_knock_again(string $src): void
    {
        $this->answer = $this->responder($src);
        $bad = $this->make($src, $this->a, 'revoked');
        $good = $this->make($src, $this->b, 'good');

        $result = $this->pull($this->a, $bad);
        $ok = $this->pull($this->b, $good);

        $this->assertMatchesRegularExpression('/\b(401|403)\b/', (string) $result['error']);
        $fresh = Integration::withoutGlobalScopes()->find($bad->id);
        $this->assertSame(Integration::ERROR, $fresh->status);
        $this->assertTrue($fresh->next_attempt_at->gt(now()->addHours(23)), 'a refused token is not asked again within minutes');
        $this->assertSame(0, $this->leads($this->a));

        $board = $this->board($this->a, $src);
        $this->assertSame('reconnect', $board['connection']['status']);
        $this->assertSame('token_refused', $board['connection']['reason']);

        $before = $this->sent();
        $this->schedule($this->a);
        $this->assertSame($before, $this->sent(), 'the schedule sends nothing for a source waiting for a person');

        $this->assertNull($ok['error']);
        $this->assertGreaterThan(0, $this->leads($this->b));
        $this->assertSame('connected', $this->board($this->b, $src)['connection']['status']);
    }

    /** @dataProvider sources */
    public function test_a_429_is_a_timed_wait_with_its_reason_recorded_and_not_a_reconnect(string $src): void
    {
        $this->answer = $this->responder($src);
        $slow = $this->make($src, $this->a, 'throttled');
        $this->make($src, $this->b, 'good');

        $result = $this->pull($this->a, $slow);

        $this->assertStringContainsString('429', (string) $result['error']);
        $fresh = Integration::withoutGlobalScopes()->find($slow->id);
        $this->assertSame(Integration::CONNECTED, $fresh->status, 'a throttled app is not a dead token');
        $this->assertSame(1, $fresh->consecutive_failures);
        $this->assertTrue($fresh->next_attempt_at->gte(now()->addSeconds(3500)), 'the wait is at least what the platform asked for');
        $this->assertStringContainsString('429', (string) $fresh->last_error);
        $this->assertStringContainsString('429', (string) IntegrationSyncRun::withoutGlobalScopes()->where('integration_id', $slow->id)->value('error'), 'the reason is on the sync history, not a silent failure');

        $board = $this->board($this->a, $src);
        $this->assertSame('connected', $board['connection']['status']);
        $this->assertSame('backoff', $board['state']);

        $before = $this->sent();
        $this->schedule($this->a);
        $this->assertSame($before, $this->sent());
    }

    /** @dataProvider sources */
    public function test_an_empty_answer_and_an_error_are_two_different_states_on_the_board(string $src): void
    {
        $this->answer = $this->responder($src, ['phones' => []]);
        $quiet = $this->make($src, $this->a, 'good');
        $broken = $this->make($src, $this->b, 'broken');

        $empty = $this->pull($this->a, $quiet);
        $error = $this->pull($this->b, $broken);

        $this->assertNull($empty['error']);
        $this->assertNotNull($error['error']);
        $this->assertTrue(Integration::withoutGlobalScopes()->find($quiet->id)->last_synced_at->gt(now()->subMinute()), 'a read that found nothing is still a read');
        $this->assertTrue(Integration::withoutGlobalScopes()->find($broken->id)->last_synced_at->lt(now()->subMinutes(59)), 'a read that failed is not');

        $this->assertSame('ok', $this->board($this->a, $src)['state']);
        $this->assertSame(0, $this->board($this->a, $src)['consecutive_failures'] ?? 0);
        $this->assertSame('backoff', $this->board($this->b, $src)['state']);
        $this->assertNotNull($this->board($this->b, $src)['last_error'] ?? Integration::withoutGlobalScopes()->find($broken->id)->last_error);
        $this->assertSame(0, $this->leads($this->a) + $this->leads($this->b));
    }

    /** @dataProvider sources */
    public function test_a_part_that_fails_keeps_what_was_read_does_not_move_the_cursor_and_is_finished_next_time(string $src): void
    {
        $phones = $src === 'linkedin' ? array_map(fn ($i) => '05520'.sprintf('%05d', $i), range(1, 103)) : $this->phones;
        $this->answer = $this->responder($src, ['failTail' => true, 'phones' => $phones]);
        $i = $this->make($src, $this->a, 'good', twoForms: true);
        $other = $this->make($src, $this->b, 'good');
        $before = Integration::withoutGlobalScopes()->find($i->id)->last_synced_at;

        $first = $this->pull($this->a, $i);

        $taken = $src === 'linkedin' ? 100 : 2;
        $this->assertNull($first['error'], 'a part failing is not the whole source failing');
        $this->assertStringContainsString('500', (string) $first['partial']);
        $this->assertSame($taken, $this->leads($this->a), 'what came back before the failure is kept');
        $fresh = Integration::withoutGlobalScopes()->find($i->id);
        $this->assertTrue($fresh->last_synced_at->equalTo($before), 'the cursor does not move over a part that was not read');
        $this->assertStringStartsWith('partial:', (string) $fresh->last_error);

        $board = $this->board($this->a, $src);
        $this->assertSame('partial', $board['delivery']['status']);
        $this->assertSame('connected', $board['connection']['status']);

        if ($src === 'x') {
            $config = $fresh->config;
            $this->assertArrayHasKey('f2', $config['x_exports'], 'the export that failed is still waiting, to be asked again');
            $this->assertArrayHasKey('f1', $config['x_cursor']);
        }

        // The source recovers: the same read finishes the job, nothing is doubled, the cursor moves.
        $this->answer = $this->responder($src, ['phones' => $phones, 'recover' => true]);
        if ($src === 'x') {
            Integration::withoutGlobalScopes()->whereKey($i->id)->update(['config' => array_merge($fresh->config, ['x_exports' => ['f1' => ['id' => 'j1', 'end' => time()], 'f2' => ['id' => 'j2', 'end' => time()]]])]);
        }
        $second = $this->pull($this->a, $i);

        $this->assertNull($second['partial']);
        $this->assertSame(count($phones), $this->leads($this->a), 'every number exactly once');
        $this->assertTrue(Integration::withoutGlobalScopes()->find($i->id)->last_synced_at->gt($before));
        $this->assertNull(Integration::withoutGlobalScopes()->find($i->id)->last_error);
        $this->assertSame(0, $this->leads($this->b), 'the other workspace was never touched');
        $this->assertNotNull($other);
    }

    public function test_a_meta_page_that_fails_after_the_first_keeps_the_first(): void
    {
        $i = $this->make('meta', $this->a, 'good');
        $page = 0;
        $this->answer = function (Request $r) use (&$page) {
            $url = urldecode($r->url());

            if (str_contains($url, '/leadgen_forms')) {
                return Http::response(['data' => [['id' => 'f1']]]);
            }

            $page++;

            return $page === 1
                ? Http::response(['data' => [['id' => 'm-1', 'created_time' => now()->toIso8601String(), 'full_name' => 'عميل', 'phone_number' => '0551000001']], 'paging' => ['next' => 'https://graph.facebook.com/v21.0/f1/leads?after=2']])
                : Http::response('boom', 500);
        };

        $result = $this->pull($this->a, $i);

        $this->assertNull($result['error']);
        $this->assertNotNull($result['partial']);
        $this->assertSame(1, $this->leads($this->a));
        $this->assertTrue(Integration::withoutGlobalScopes()->find($i->id)->last_synced_at->lt(now()->subMinutes(59)));
    }

    /** @dataProvider sources */
    public function test_running_again_never_doubles_a_customer_and_workspaces_keep_their_own(string $src): void
    {
        $this->answer = $this->responder($src);
        $a = $this->make($src, $this->a, 'good');
        $b = $this->make($src, $this->b, 'good');

        foreach ([1, 2, 3] as $round) {
            $this->pull($this->a, $a);
            $this->pull($this->b, $b);
        }

        $this->assertSame(count($this->phones), $this->leads($this->a));
        $this->assertSame(count($this->phones), $this->leads($this->b), 'the same numbers in the other workspace are that workspace\'s own leads');
    }

    public function test_new_credentials_end_the_wait_a_refused_token_earned(): void
    {
        $this->answer = $this->responder('tiktok');
        $i = $this->make('tiktok', $this->a, 'revoked');
        $this->pull($this->a, $i);
        $this->assertTrue(Integration::withoutGlobalScopes()->find($i->id)->next_attempt_at->gt(now()->addHours(23)));

        $this->actingAs($this->a['admin'])->patchJson('/api/v1/integrations/'.$i->uuid, ['credentials' => ['access_token' => 'tt-good-new']])->assertOk();

        $fresh = Integration::withoutGlobalScopes()->find($i->id);
        $this->assertNull($fresh->next_attempt_at);
        $this->assertSame(0, $fresh->consecutive_failures);
        $this->assertSame(Integration::CONNECTED, $fresh->status);

        $this->schedule($this->a);
        $this->assertSame(count($this->phones), $this->leads($this->a), 'the next poll uses the new token at once');
    }

    public static function sources(): array
    {
        return self::SOURCES;
    }
}
