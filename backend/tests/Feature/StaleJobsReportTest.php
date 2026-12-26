<?php

namespace Tests\Feature;

use App\Domain\Queues\StaleJobsReport;
use App\Models\PlatformAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * The dry run classifies by name and reads nothing but names; only the platform owner reaches it, and a company
 * administrator is answered with not-found, like every other console route.
 */
class StaleJobsReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_class_is_a_sender_a_reader_or_unknown_by_its_name(): void
    {
        $this->assertSame('sender', StaleJobsReport::classify('SendQueuedEmail'));
        $this->assertSame('sender', StaleJobsReport::classify('NotifyManagers'));
        $this->assertSame('safe', StaleJobsReport::classify('SyncSheetRows'));
        $this->assertSame('safe', StaleJobsReport::classify('RecomputeScores'));
        $this->assertSame('unknown', StaleJobsReport::classify('Frobnicate'));
    }

    public function test_only_the_platform_owner_reaches_the_dry_run_and_a_company_admin_gets_not_found(): void
    {
        $company = $this->provisionTenant('Queue Co');
        $other = $this->provisionTenant('Queue Other');

        $this->actingAs($company['admin'])->getJson('/api/v1/super-admin/queue-health/default/stale')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->actingAs($other['admin'])->getJson('/api/v1/super-admin/queue-health/default/stale')->assertNotFound();
    }

    /** A real Redis list when one answers (CI has one); otherwise this test is reported as skipped, never passed silently. */
    public function test_the_dry_run_groups_real_waiting_jobs_and_the_owner_decision_is_audited_without_deleting(): void
    {
        try {
            $redis = Redis::connection((string) config('queue.connections.redis.connection', 'default'));
            $redis->ping();
        } catch (\Throwable) {
            $this->markTestSkipped('No Redis answers here; CI runs this against a real one.');
        }

        config(['queue.default' => 'redis']);
        $key = 'queues:heavy';
        $redis->del($key);
        $old = microtime(true) - 86400 * 39;
        foreach ([['App\\Jobs\\SendQueuedEmail', 3], ['App\\Jobs\\SendQueuedEmail', 1], ['App\\Jobs\\SyncSheetRows', 0]] as [$name, $attempts]) {
            $redis->rpush($key, json_encode(['displayName' => $name, 'attempts' => $attempts, 'pushedAt' => $old, 'data' => ['secret' => 'never read']]));
        }

        try {
            $owner = $this->makePlatformOwner();
            $report = $this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health/heavy/stale')->assertOk()->json('data.report');
            $classes = collect($report['classes'])->keyBy('job');

            $this->assertSame(3, $report['waiting']);
            $this->assertSame(2, $classes['SendQueuedEmail']['count']);
            $this->assertSame('sender', $classes['SendQueuedEmail']['kind']);
            $this->assertSame(3, $classes['SendQueuedEmail']['max_attempts']);
            $this->assertSame('safe', $classes['SyncSheetRows']['kind']);
            $this->assertStringNotContainsString('never read', json_encode($report));

            // A decision needs the explicit confirmation, is audited, and removes nothing from the queue.
            $this->postJson('/api/v1/super-admin/queue-health/heavy/stale/decision', ['job' => 'SendQueuedEmail', 'decision' => 'keep'])->assertStatus(422);
            $this->postJson('/api/v1/super-admin/queue-health/heavy/stale/decision', ['job' => 'SendQueuedEmail', 'decision' => 'keep', 'confirm' => true])->assertOk();
            $this->assertSame(1, PlatformAuditLog::where('action', 'queue.stale_decision')->count());
            $this->assertSame(3, (int) $redis->llen($key));

            $again = collect($this->getJson('/api/v1/super-admin/queue-health/heavy/stale')->json('data.report.classes'))->keyBy('job');
            $this->assertSame('keep', $again['SendQueuedEmail']['decision']);
        } finally {
            $redis->del($key);
        }
    }

    public function test_a_company_administrator_cannot_decide_and_the_decision_route_answers_not_found(): void
    {
        $company = $this->provisionTenant('Queue Decide Co');
        $other = $this->provisionTenant('Queue Decide Other');

        foreach ([$company, $other] as $t) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($t['admin'])->postJson('/api/v1/super-admin/queue-health/default/stale/decision', ['job' => 'SendQueuedEmail', 'decision' => 'keep', 'confirm' => true])->assertNotFound();
        }

        $this->assertSame(0, PlatformAuditLog::where('action', 'queue.stale_decision')->count());
    }
}
