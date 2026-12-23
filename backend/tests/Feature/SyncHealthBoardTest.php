<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Integration;
use App\Models\IntegrationSyncRun;
use App\Models\PullFailure;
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
        $i = $this->source($this->a, 'snapchat', ['last_synced_at' => now()->subMinutes(2)]);
        $this->recordRun($this->a, $i, ['fetched' => 10, 'created' => 3, 'updated' => 2, 'duplicates' => 1, 'skipped' => 4, 'failed' => 1, 'pages' => 2, 'ran_at' => now()->subMinutes(10)]);
        $this->recordRun($this->a, $i, ['fetched' => 5, 'created' => 1, 'updated' => 0, 'duplicates' => 0, 'skipped' => 4, 'failed' => 0, 'pages' => 1, 'ran_at' => now()->subMinutes(2)]);

        $row = $this->row($this->board($this->a), 'snapchat');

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
        $failing = $this->source($this->a, 'snapchat', ['consecutive_failures' => 1, 'last_synced_at' => now()->subMinutes(3)]);
        $this->asTenant($this->a['tenant'], fn () => PullFailure::create(['integration_id' => $failing->id, 'row_key' => 'x', 'error' => 'Throwable', 'first_failed_at' => now(), 'last_failed_at' => now()]));

        $board = $this->board($this->a);

        $this->assertSame('late', $this->row($board, 'tiktok')['state']);
        $this->assertSame('failing', $this->row($board, 'snapchat')['state']);
        $this->assertSame(1, $this->row($board, 'snapchat')['unresolved_rows']);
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
}
