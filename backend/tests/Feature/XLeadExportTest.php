<?php

namespace Tests\Feature;

use App\Domain\Integrations\IntegrationCapabilities;
use App\Models\AdConnection;
use App\Models\Integration;
use App\Models\Lead;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** X lead gen cards: forms listed, an export job started, polled across rounds, downloaded once, signed with the workspace's own keys. */
class XLeadExportTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        $this->a = $this->provisionTenant('X Alpha');
        $this->b = $this->provisionTenant('X Beta');
    }

    private function connect(array $t, string $tag): Integration
    {
        $this->asTenant($t['tenant'], fn () => AdConnection::create([
            'platform' => 'x', 'credentials' => ['consumer_key' => "ck-$tag", 'consumer_secret' => "cs-$tag", 'access_token' => "at-$tag", 'access_token_secret' => "ats-$tag"],
            'config' => [], 'mode' => 'live', 'is_active' => true,
        ]));
        $this->actingAs($t['admin'])->postJson('/api/v1/ad-connections/x/leads', ['account_id' => 'acct1'])->assertOk();
        app('auth')->forgetGuards();

        return Integration::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('provider', 'x')->sole();
    }

    private function pull(array $t, Integration $i): array
    {
        return $this->asTenant($t['tenant'], fn () => app(LeadPuller::class)->pull($t['tenant'], $i->fresh()));
    }

    public function test_a_job_is_started_then_collected_on_a_later_round_and_formats_collapse_to_one_lead(): void
    {
        $i = $this->connect($this->a, 'a');
        Http::fake([
            'ads-api.x.com/12/accounts/acct1/lead_forms*' => Http::response(['data' => [['id' => 'f1']]]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports/job9/download*' => Http::response([['FULL_NAME' => 'Huda', 'PHONE_NUMBER' => '0512345678'], ['FULL_NAME' => 'Huda', 'PHONE_NUMBER' => '+966 51 234 5678']]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports/job9*' => Http::response(['data' => ['status' => 'COMPLETED']]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports*' => Http::response(['data' => ['id' => 'job9']]),
        ]);

        $first = $this->pull($this->a, $i);
        $this->assertNull($first['error']);
        $this->assertSame(0, $first['fetched'], 'a job takes time: nothing is waited for');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), 'entity_type=leads') && str_contains($r->url(), 'lead_form_id=f1') && str_starts_with($r->header('Authorization')[0], 'OAuth ') && str_contains($r->header('Authorization')[0], 'ck-a'));

        $second = $this->pull($this->a, $i);
        $this->assertSame(2, $second['fetched']);
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame('x', Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->value('platform'));

        // The collected window is closed: the next round starts a new job, it does not read the old one again.
        $config = Integration::withoutGlobalScopes()->find($i->id)->config;
        $this->assertSame([], $config['x_exports']);
        $this->assertArrayHasKey('f1', $config['x_cursor']);
        $this->assertArrayNotHasKey('consumer_secret', (array) Integration::withoutGlobalScopes()->find($i->id)->credentials, 'the keys are borrowed, never copied');
    }

    public function test_a_job_still_running_is_left_alone(): void
    {
        $i = $this->connect($this->a, 'a');
        Http::fake([
            'ads-api.x.com/12/accounts/acct1/lead_forms*' => Http::response(['data' => [['id' => 'f1']]]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports/job1*' => Http::response(['data' => ['status' => 'PROCESSING']]),
            'ads-api.x.com/12/accounts/acct1/ad-export/api/v1/exports*' => Http::response(['data' => ['id' => 'job1']]),
        ]);

        $this->pull($this->a, $i);
        $this->pull($this->a, $i);

        Http::assertSentCount(4); // forms, create; forms, status — and nothing downloaded
        $this->assertSame('job1', Integration::withoutGlobalScopes()->find($i->id)->config['x_exports']['f1']['id']);
    }

    public function test_a_non_admin_key_reads_as_reconnect(): void
    {
        $i = $this->connect($this->a, 'a');
        Http::fake(['ads-api.x.com/*' => Http::response(['errors' => [['code' => 'UNAUTHORIZED_ACCESS']]], 403)]);

        $result = $this->pull($this->a, $i);

        $this->assertStringContainsString('403', (string) $result['error']);
        $this->assertSame(Integration::ERROR, $i->fresh()->status);
    }

    public function test_each_workspace_signs_with_its_own_keys_and_never_sees_the_others_leads(): void
    {
        $ia = $this->connect($this->a, 'a');
        $this->connect($this->b, 'b');
        Http::fake([
            'ads-api.x.com/12/accounts/acct1/lead_forms*' => Http::response(['data' => []]),
        ]);

        $this->pull($this->a, $ia);

        Http::assertSent(fn ($r) => str_contains($r->header('Authorization')[0], 'ck-a'));
        Http::assertNotSent(fn ($r) => str_contains($r->header('Authorization')[0], 'ck-b'));
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count());
        // B's admin cannot use A's connection to register a source it does not hold.
        $this->asTenant($this->b['tenant'], fn () => AdConnection::query()->delete());
        $this->actingAs($this->b['admin'])->postJson('/api/v1/ad-connections/x/leads', ['account_id' => 'acct1'])->assertStatus(422);
    }

    /** Synthetic history in an isolated test workspace: 70 days back is read as three windows, once each, and never leaks. */
    public function test_a_history_start_reads_forward_in_thirty_day_windows_without_overlap_or_duplicates(): void
    {
        $i = $this->connect($this->a, 'a');
        $other = $this->connect($this->b, 'b');
        $from = now()->subDays(70)->toDateString();
        DB::table('integrations')->where('id', $i->id)->update(['config' => json_encode(array_merge((array) $i->config, ['x_history_from' => $from]))]);
        $windows = [];
        Http::fake(function ($request) use (&$windows) {
            $url = $request->url();

            if (str_contains($url, '/lead_forms')) {
                return Http::response(['data' => [['id' => 'f1']]]);
            }

            if ($request->method() === 'POST') {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $windows[] = [(int) $q['start_epoch'], (int) $q['end_epoch']];

                return Http::response(['data' => ['id' => 'job'.count($windows)]]);
            }

            if (str_contains($url, '/download')) {
                return Http::response([['FULL_NAME' => 'Synthetic '.count($windows), 'PHONE_NUMBER' => '05123456'.str_pad((string) count($windows), 2, '0', STR_PAD_LEFT)]]);
            }

            return Http::response(['data' => ['status' => 'COMPLETED']]);
        });

        for ($round = 0; $round < 8; $round++) {
            $this->pull($this->a, $i);
        }

        $this->assertGreaterThanOrEqual(3, count($windows));
        $this->assertSame(strtotime($from), $windows[0][0], 'the first window starts at the asked date');
        $this->assertSame(30 * 86400, $windows[0][1] - $windows[0][0]);

        foreach (array_slice($windows, 1, 2) as $n => $w) {
            $this->assertSame($windows[$n][1], $w[0], 'each window starts where the last ended');
        }

        $this->assertGreaterThanOrEqual(2, Lead::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count(), 'each collected window brings its own people');
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->b['tenant']->id)->count(), 'the other workspace holds nothing');
        $this->assertArrayNotHasKey('catchup_from', Integration::withoutGlobalScopes()->find($i->id)->config);
        $this->assertArrayNotHasKey('x_history_from', Integration::withoutGlobalScopes()->find($other->id)->config);
    }

    public function test_the_matrix_says_what_x_really_offers(): void
    {
        $matrix = (new IntegrationCapabilities)->matrix();

        $this->assertNotNull($matrix['x']['lead_pull']['status']);
        $this->assertNotNull($matrix['x']['history_import']['status'], 'history is read in windows, by the same export jobs');
        $this->assertSame('platform_has_no_push', $matrix['x']['webhook']['reason']);
        // X sign-in is built (OAuth 1.0a, each workspace approves for its own access pair): the cell holds a status, not a "not offered" reason.
        $this->assertNotNull($matrix['x']['oauth']['status']);
        $this->assertArrayNotHasKey('reason', $matrix['x']['oauth']);
    }
}
