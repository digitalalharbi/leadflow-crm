<?php

namespace Tests\Feature;

use App\Domain\Integrations\SyncHealthBoard;
use App\Enums\Role;
use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Models\PullFailure;
use App\Models\WebhookEndpoint;
use App\Models\WebhookLog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The board that says, per lead source, when it last read, what that did, when it reads next and whether it is in trouble. */
class SyncHealthBoardTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Board A');
        $this->b = $this->provisionTenant('Board B');
    }

    private function source(array $t, string $provider, array $attributes = []): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create($attributes + [
            'provider' => $provider, 'name' => 'مصدر '.$provider, 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv', 'ad_account_id' => 'acc'],
        ]));
    }

    private function recordRun(array $t, Integration $i, array $attributes = []): void
    {
        $this->asTenant($t['tenant'], fn () => IntegrationSyncRun::create($attributes + ['integration_id' => $i->id, 'ran_at' => now()]));
    }

    private function board(array $t): array
    {
        return $this->actingAs($t['admin'])->getJson('/api/v1/integrations/sync-health')->assertOk()->json('data');
    }

    private function row(array $board, string $provider): array
    {
        return collect($board['sources'])->firstWhere('provider', $provider);
    }

    public function test_a_source_never_read_has_no_numbers_not_zeros(): void
    {
        $this->source($this->a, 'tiktok');

        $row = $this->row($this->board($this->a), 'tiktok');

        $this->assertNull($row['last_synced_at']);
        $this->assertNull($row['last_run']);
        $this->assertSame('awaiting', $row['state']);
        $this->assertNotNull($row['next_run_at'], 'the scheduler will still ask it on the next tick');
    }

    public function test_the_last_pull_and_the_day_are_read_from_the_history(): void
    {
        $i = $this->source($this->a, 'meta', ['last_synced_at' => now()->subMinutes(2)]);
        $this->recordRun($this->a, $i, ['fetched' => 10, 'created' => 3, 'updated' => 2, 'duplicates' => 1, 'skipped' => 4, 'failed' => 1, 'pages' => 2, 'ran_at' => now()->subMinutes(10)]);
        $this->recordRun($this->a, $i, ['fetched' => 5, 'created' => 1, 'updated' => 0, 'duplicates' => 0, 'skipped' => 4, 'failed' => 0, 'pages' => 1, 'ran_at' => now()->subMinutes(2)]);

        $row = $this->row($this->board($this->a), 'meta');

        $this->assertSame('ok', $row['state']);
        $this->assertSame(5, $row['last_run']['fetched']);
        $this->assertSame(1, $row['last_run']['pages']);
        $this->assertSame(['runs' => 2, 'fetched' => 15, 'created' => 4, 'updated' => 2, 'deduped' => 9, 'failed' => 1], $row['day']);
        $this->assertCount(2, $row['trend']);
        $this->assertSame(0, $row['unresolved_rows']);
    }

    public function test_a_source_backing_off_reports_when_it_will_be_asked_again(): void
    {
        $this->source($this->a, 'tiktok', ['consecutive_failures' => 3, 'last_error' => 'TikTok Business API error: 429', 'next_attempt_at' => now()->addMinutes(40), 'last_synced_at' => now()->subHour()]);

        $row = $this->row($this->board($this->a), 'tiktok');

        $this->assertSame('backoff', $row['state']);
        $this->assertTrue(CarbonImmutable::parse($row['next_run_at'])->gte(now()->addMinutes(39)));
    }

    public function test_a_source_that_stopped_reading_is_late_and_one_that_is_failing_says_so(): void
    {
        $this->source($this->a, 'tiktok', ['last_synced_at' => now()->subHours(3)]);
        $failing = $this->source($this->a, 'meta', ['consecutive_failures' => 1, 'last_synced_at' => now()->subMinutes(3)]);
        $this->asTenant($this->a['tenant'], fn () => PullFailure::create(['integration_id' => $failing->id, 'row_key' => 'x', 'error' => 'Throwable', 'first_failed_at' => now(), 'last_failed_at' => now()]));

        $board = $this->board($this->a);

        $this->assertSame('late', $this->row($board, 'tiktok')['state']);
        $this->assertSame('failing', $this->row($board, 'meta')['state']);
        $this->assertSame(1, $this->row($board, 'meta')['unresolved_rows']);
        $this->assertSame(2, $board['totals']['attention']);
    }

    public function test_no_credential_ever_leaves_the_server(): void
    {
        $this->source($this->a, 'tiktok', ['credentials' => ['access_token' => 'SECRET-TOKEN-VALUE', 'advertiser_id' => 'adv']]);

        $response = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/sync-health');

        $this->assertStringNotContainsString('SECRET-TOKEN-VALUE', $response->getContent());
        $this->assertStringNotContainsString('credentials', $response->getContent());
    }

    public function test_one_workspace_cannot_see_anothers_sources_or_runs(): void
    {
        $mine = $this->source($this->a, 'tiktok', ['name' => 'مصدر خاص بالأول']);
        $this->recordRun($this->a, $mine, ['fetched' => 99, 'created' => 99]);
        $this->source($this->b, 'snapchat');

        $board = $this->board($this->b);

        $this->assertContains('snapchat', array_column($board['sources'], 'provider'));
        $this->assertNull(collect($board['sources'])->firstWhere('name', 'مصدر خاص بالأول'));
        $this->assertStringNotContainsString('مصدر خاص بالأول', json_encode($board));
        $this->assertSame(0, $this->row($board, 'snapchat')['day']['fetched']);
    }

    public function test_the_board_needs_a_signed_in_person_with_the_integrations_permission(): void
    {
        $this->getJson('/api/v1/integrations/sync-health')->assertUnauthorized();

        $sales = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->actingAs($sales)->getJson('/api/v1/integrations/sync-health')->assertForbidden();
    }

    public function test_a_source_with_a_long_history_reports_the_newest_dozen_and_the_whole_day(): void
    {
        $mine = $this->source($this->a, 'tiktok');
        $theirs = $this->source($this->b, 'tiktok');

        foreach (range(1, 30) as $minutes) {
            $this->recordRun($this->a, $mine, ['fetched' => $minutes, 'created' => 1, 'ran_at' => now()->subMinutes($minutes)]);
            $this->recordRun($this->b, $theirs, ['fetched' => 999, 'created' => 9, 'ran_at' => now()->subSeconds($minutes)]);
        }

        $row = $this->row($this->board($this->a), 'tiktok');

        $this->assertCount(12, $row['trend']);
        // The last run is the newest of mine (one minute ago), never the other workspace's.
        $this->assertSame(1, $row['last_run']['fetched']);
        // The day still counts every run of the day, not only the twelve of the trend.
        $this->assertSame(30, $row['day']['runs']);
        $this->assertSame(30, $row['day']['created']);
    }

    public function test_connection_and_delivery_are_told_apart_with_the_real_reason(): void
    {
        $this->source($this->a, 'tiktok', ['last_synced_at' => now()->subMinutes(3), 'consecutive_failures' => 2, 'last_error' => 'TikTok Business API error: 401 token']);
        $this->source($this->a, 'meta', ['last_synced_at' => now()->subMinutes(3), 'is_active' => true]);
        $this->source($this->a, 'linkedin', ['is_active' => false]);

        $board = $this->board($this->a);
        $tiktok = $this->row($board, 'tiktok');

        $this->assertSame('failing', $tiktok['delivery']['status']);
        $this->assertSame('read_failed', $tiktok['delivery']['reason']);
        $this->assertSame('ok', $this->row($board, 'meta')['delivery']['status']);
        $this->assertSame('connected', $this->row($board, 'meta')['connection']['status']);
        $this->assertSame('paused', $this->row($board, 'linkedin')['connection']['status']);
        $this->assertSame('idle', $this->row($board, 'linkedin')['delivery']['status']);
    }

    public function test_attempt_success_and_checkpoint_are_separate_and_absent_when_unknown(): void
    {
        $i = $this->source($this->a, 'meta', ['last_synced_at' => now()->subHour()]);
        $this->recordRun($this->a, $i, ['ran_at' => now()->subMinutes(5), 'window_from' => now()->subDay()]);

        $row = $this->row($this->board($this->a), 'meta');
        $this->assertNotNull($row['last_attempt_at']);
        $this->assertNotNull($row['last_success_at']);
        $this->assertNotNull($row['checkpoint_at']);

        $this->source($this->a, 'tiktok');
        $never = $this->row($this->board($this->a), 'tiktok');
        $this->assertNull($never['last_attempt_at']);
        $this->assertNull($never['last_success_at']);
        $this->assertNull($never['checkpoint_at']);
        $this->assertSame(0, $never['signature_rejections']['count']);
    }

    public function test_a_snapchat_delivery_with_a_bad_signature_is_counted_once_a_minute_and_only_for_its_own_workspace(): void
    {
        $snapA = $this->source($this->a, 'snapchat', ['credentials' => ['hmac_secrets' => ['shh-secret']]]);
        $snapB = $this->source($this->b, 'snapchat', ['credentials' => ['hmac_secrets' => ['other']]]);
        $key = $this->asTenant($this->a['tenant'], fn () => WebhookEndpoint::issue($snapA->id, 'x')[0]->key);
        $body = json_encode(['lead_id' => 'l1']);
        $headers = ['HTTP_SIGNATURE' => 'forged', 'HTTP_T' => '1767225600', 'CONTENT_TYPE' => 'application/json'];

        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $headers, $body)->assertStatus(401);
        $this->call('POST', "/api/v1/integrations/snapchat/webhook/{$key}", [], [], [], $headers, $body)->assertStatus(401);

        $row = $this->row($this->board($this->a), 'snapchat');
        $this->assertSame(1, $row['signature_rejections']['count'], 'a flood of forged calls is one write a minute');
        $this->assertSame('failing', $row['delivery']['status']);
        $this->assertSame('signature_rejected', $row['delivery']['reason']);

        $this->assertSame(0, $this->row($this->board($this->b), 'snapchat')['signature_rejections']['count']);
        $this->assertNotNull($snapB);
    }

    public function test_an_unknown_endpoint_is_refused_without_writing_anything(): void
    {
        $this->source($this->a, 'snapchat');
        $this->call('POST', '/api/v1/integrations/snapchat/webhook/does-not-exist', [], [], [], ['HTTP_SIGNATURE' => 'x', 'HTTP_T' => '1'], '{}')->assertStatus(401);

        $this->assertSame(0, $this->row($this->board($this->a), 'snapchat')['signature_rejections']['count']);
    }

    public function test_a_meta_delivery_with_a_bad_signature_is_counted_for_the_workspace_that_owns_the_page_only(): void
    {
        config(['integrations.meta.app_secret' => 'app-secret']);
        $this->source($this->a, 'meta', ['config' => ['page_ids' => ['111222333']]]);
        $this->source($this->b, 'meta', ['config' => ['page_ids' => ['999888777']]]);
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '111222333', 'changes' => [['field' => 'leadgen', 'value' => ['page_id' => '111222333', 'leadgen_id' => '555']]]]]]);
        $headers = ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=forged', 'CONTENT_TYPE' => 'application/json'];

        $this->call('POST', '/api/v1/integrations/meta/webhook', [], [], [], $headers, $body)->assertStatus(403);
        $this->call('POST', '/api/v1/integrations/meta/webhook', [], [], [], $headers, $body)->assertStatus(403);

        $row = $this->row($this->board($this->a), 'meta');
        $this->assertSame(1, $row['signature_rejections']['count'], 'one write a minute');
        $this->assertSame('partial', $row['delivery']['status']);
        $this->assertSame('signature_rejected', $row['delivery']['reason']);
        $this->assertSame(0, $this->row($this->board($this->b), 'meta')['signature_rejections']['count'], 'tenant B never sees tenant A refusals');
    }

    public function test_a_meta_delivery_naming_no_known_page_or_a_page_two_workspaces_claim_writes_nothing(): void
    {
        config(['integrations.meta.app_secret' => 'app-secret']);
        $this->source($this->a, 'meta', ['config' => ['page_ids' => ['111']]]);
        $this->source($this->b, 'meta', ['config' => ['page_ids' => ['111']]]);
        $headers = ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=forged', 'CONTENT_TYPE' => 'application/json'];

        foreach ([['id' => '424242'], ['id' => '111'], ['id' => 'not-digits']] as $entry) {
            $this->call('POST', '/api/v1/integrations/meta/webhook', [], [], [], $headers, json_encode(['object' => 'page', 'entry' => [$entry]]))->assertStatus(403);
        }
        $this->call('POST', '/api/v1/integrations/meta/webhook', [], [], [], $headers, 'not json')->assertStatus(403);

        $this->assertSame(0, $this->row($this->board($this->a), 'meta')['signature_rejections']['count']);
        $this->assertSame(0, $this->row($this->board($this->b), 'meta')['signature_rejections']['count']);
    }

    public function test_a_linkedin_delivery_with_a_bad_signature_is_counted_for_the_workspace_that_reads_the_account_only(): void
    {
        config(['integrations.linkedin.client_secret' => 'li-secret']);
        $this->source($this->a, 'linkedin', ['credentials' => ['access_token' => 't', 'account_id' => '501234567']]);
        $this->source($this->b, 'linkedin', ['credentials' => ['access_token' => 't', 'account_id' => '509999999']]);
        $body = json_encode([['type' => 'LEAD_ACTION', 'leadAction' => 'CREATED', 'leadGenFormResponse' => 'urn:li:leadGenFormResponse:abc', 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:501234567']]]);
        $headers = ['HTTP_X_LI_SIGNATURE' => 'deadbeef', 'CONTENT_TYPE' => 'application/json'];

        $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], $headers, $body)->assertStatus(403);
        $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], $headers, $body)->assertStatus(403);

        $row = $this->row($this->board($this->a), 'linkedin');
        $this->assertSame(1, $row['signature_rejections']['count']);
        $this->assertSame('signature_rejected', $row['delivery']['reason']);
        $this->assertSame(0, $this->row($this->board($this->b), 'linkedin')['signature_rejections']['count']);

        $unknown = json_encode([['owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:1']]]);
        $this->call('POST', '/api/v1/integrations/linkedin/webhook', [], [], [], $headers, $unknown)->assertStatus(403);
        $this->assertSame(1, $this->row($this->board($this->a), 'linkedin')['signature_rejections']['count'], 'an unknown account writes nothing');
    }

    /** Two sources of one kind keep their own last event: one going quiet is not hidden by the other still receiving. */
    public function test_two_sources_of_the_same_kind_are_read_one_by_one_and_never_across_workspaces(): void
    {
        $mine = $this->asTenant($this->a['tenant'], function () {
            $quiet = Integration::create(['provider' => 'generic_webhook', 'name' => 'Quiet form', 'is_active' => true, 'status' => Integration::CONNECTED]);
            $busy = Integration::create(['provider' => 'generic_webhook', 'name' => 'Busy form', 'is_active' => true, 'status' => Integration::CONNECTED]);
            foreach ([[$quiet, now()->subDays(20)], [$busy, now()->subHour()]] as [$integration, $at]) {
                [$endpoint] = WebhookEndpoint::issue($integration->id, $integration->name);
                WebhookLog::create(['tenant_id' => $integration->tenant_id, 'webhook_endpoint_id' => $endpoint->id, 'provider' => 'generic_webhook', 'status' => 'accepted', 'http_status' => 200, 'received_at' => $at]);
            }

            return [$quiet, $busy];
        });
        // The other workspace's source of the same kind received a moment ago: it must not make ours look alive.
        $this->asTenant($this->b['tenant'], function () {
            $theirs = Integration::create(['provider' => 'generic_webhook', 'name' => 'Quiet form', 'is_active' => true, 'status' => Integration::CONNECTED]);
            [$endpoint] = WebhookEndpoint::issue($theirs->id, 'x');
            WebhookLog::create(['tenant_id' => $theirs->tenant_id, 'webhook_endpoint_id' => $endpoint->id, 'provider' => 'generic_webhook', 'status' => 'accepted', 'http_status' => 200, 'received_at' => now()]);
        });

        $rows = collect($this->board($this->a)['sources'])->keyBy('name');
        $this->assertSame('silent', $rows['Quiet form']['delivery']['status']);
        $this->assertSame('ok', $rows['Busy form']['delivery']['status']);
        $theirs = collect($this->board($this->b)['sources'])->firstWhere('name', 'Quiet form');
        $this->assertSame('ok', $theirs['delivery']['status']);
    }

    public function test_the_attention_number_is_the_length_of_the_failing_and_silent_list_and_belongs_to_one_workspace(): void
    {
        // A pull source that is late, a pull source with a refused row, a push source quiet past its own threshold,
        // a healthy one and a paused failing one (not counted): the number is exactly the sources the lists hold.
        $this->source($this->a, 'tiktok', ['last_synced_at' => now()->subHours(3)]);
        $withRow = $this->source($this->a, 'meta', ['last_synced_at' => now()->subMinutes(3)]);
        $this->asTenant($this->a['tenant'], fn () => PullFailure::create(['integration_id' => $withRow->id, 'row_key' => 'x', 'error' => 'Throwable', 'first_failed_at' => now(), 'last_failed_at' => now()]));
        $this->asTenant($this->a['tenant'], function () {
            $quiet = Integration::create(['provider' => 'generic_webhook', 'name' => 'Quiet form', 'is_active' => true, 'status' => Integration::CONNECTED, 'config' => ['silent_after_hours' => 2]]);
            [$endpoint] = WebhookEndpoint::issue($quiet->id, $quiet->name);
            WebhookLog::create(['tenant_id' => $quiet->tenant_id, 'webhook_endpoint_id' => $endpoint->id, 'provider' => 'generic_webhook', 'status' => 'accepted', 'http_status' => 200, 'received_at' => now()->subHours(6)]);
        });
        $this->source($this->a, 'linkedin', ['last_synced_at' => now()->subMinutes(2)]);
        $this->source($this->a, 'x', ['is_active' => false, 'consecutive_failures' => 4]);
        $this->source($this->b, 'tiktok', ['last_synced_at' => now()->subHours(9)]);

        $board = $this->board($this->a);
        $list = collect($board['sources'])->where('active', true)->filter(fn ($s) => SyncHealthBoard::isFailing($s) || SyncHealthBoard::isSilent($s));

        $this->assertSame($list->count(), $board['totals']['attention']);
        $this->assertGreaterThanOrEqual(3, $board['totals']['attention']);
        $this->assertSame(1, $this->board($this->b)['totals']['attention']);
    }

    /** A sheet read on time that has brought nobody for longer than its own quiet limit is silent, by new leads and not by read lateness; each source shows its own number; two workspaces. */
    public function test_a_pull_source_read_on_time_with_no_new_leads_is_silent_by_its_own_number_and_never_by_another_workspace(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            Integration::create(['provider' => 'google_sheets', 'name' => 'Sheet A', 'is_active' => true, 'status' => Integration::CONNECTED, 'last_synced_at' => now()->subMinutes(5), 'config' => ['silent_after_hours' => 24]]);
            $lead = Lead::create(['full_name' => 'عميل تجريبي', 'phone_normalized' => '+9665000'.random_int(10000, 99999), 'status' => 'new']);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'google_sheets', 'provider_lead_id' => 'row-1', 'received_at' => now()->subHours(30), 'was_duplicate' => false]);
        });
        $this->asTenant($this->b['tenant'], function () {
            Integration::create(['provider' => 'google_sheets', 'name' => 'Sheet B', 'is_active' => true, 'status' => Integration::CONNECTED, 'last_synced_at' => now()->subMinutes(5)]);
            $lead = Lead::create(['full_name' => 'عميل تجريبي', 'phone_normalized' => '+9665000'.random_int(10000, 99999), 'status' => 'new']);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'google_sheets', 'provider_lead_id' => 'row-2', 'received_at' => now()->subHour(), 'was_duplicate' => false]);
        });

        $mine = $this->row($this->board($this->a), 'google_sheets');
        $this->assertSame('silent', $mine['delivery']['status']);
        $this->assertSame('no_leads_quiet', $mine['delivery']['reason']);
        $this->assertSame(24, $mine['delivery']['silent_after_hours']);

        $theirs = $this->row($this->board($this->b), 'google_sheets');
        $this->assertSame('ok', $theirs['delivery']['status'], 'a recent row in B is B\'s; A\'s quiet sheet does not touch it');
        $this->assertGreaterThan(24, $theirs['delivery']['silent_after_hours'], 'a sheet without an owner number gets its kind\'s own, longer default');

        $board = $this->board($this->a);
        $silent = collect($board['sources'])->filter(fn ($s) => SyncHealthBoard::isSilent($s));
        $lag = collect($this->actingAs($this->a['admin'])->getJson('/api/v1/data-quality')->assertOk()->json('data.checks'))->firstWhere('key', 'event_lag');
        $this->assertSame($silent->count(), $lag['count']);
        $this->assertCount($lag['count'], $lag['breakdown']);
    }
}
