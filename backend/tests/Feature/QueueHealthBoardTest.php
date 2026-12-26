<?php

namespace Tests\Feature;

use App\Domain\Queues\QueueDepthProbe;
use App\Models\PlatformAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The platform's queue board: failures by job class and queue, depth, and nothing a customer wrote.
 * Tenant isolation: a workspace — admin included — gets 404 from the route, and the board holds no tenant data.
 */
class QueueHealthBoardTest extends TestCase
{
    use RefreshDatabase;

    private function failed(string $job, string $queue, string $exception, $at = null, string $payloadExtra = ''): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => $queue,
            'payload' => '{"uuid":"x","displayName":"'.str_replace('\\', '\\\\', $job).'"'.$payloadExtra.'}',
            'exception' => $exception, 'failed_at' => $at ?? now(),
        ]);
    }

    public function test_a_workspace_never_reaches_the_board_even_as_admin(): void
    {
        $t = $this->provisionTenant('Queue Co');
        $this->failed('App\\Jobs\\SendQueuedEmail', 'default', 'RuntimeException: boom');

        $this->actingAs($t['admin'])->getJson('/api/v1/super-admin/queue-health')->assertNotFound();
        $this->getJson('/api/v1/super-admin/queue-health')->assertNotFound();
    }

    public function test_failures_are_grouped_by_class_and_queue_with_counts_and_a_reason(): void
    {
        $owner = $this->makePlatformOwner();
        $this->failed('App\\Jobs\\SendQueuedEmail', 'default', "RuntimeException: SMTP refused\n#0 trace");
        $this->failed('App\\Jobs\\SendQueuedEmail', 'default', "RuntimeException: SMTP refused again\n#0 trace");
        $this->failed('App\\Jobs\\SyncSheetSource', 'heavy', 'RuntimeException: grant revoked', now()->subDays(3));

        $data = $this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health')->assertOk()->json('data');

        $mail = collect($data['classes'])->firstWhere('job', 'SendQueuedEmail');
        $sheet = collect($data['classes'])->firstWhere('job', 'SyncSheetSource');

        $this->assertSame(2, $mail['count_24h']);
        $this->assertSame('default', $mail['queue']);
        $this->assertSame('RuntimeException: SMTP refused again', $mail['reason']);
        $this->assertCount(24, $mail['hourly']);
        $this->assertSame(2, array_sum($mail['hourly']));
        // Three days old: inside the window, outside the last day.
        $this->assertSame(0, $sheet['count_24h']);
        $this->assertSame(1, $sheet['count_window']);
        $this->assertSame(2, $data['totals']['failed_24h']);
        $this->assertSame(3, $data['totals']['failed_window']);
    }

    public function test_a_customers_details_never_leave_the_server(): void
    {
        $owner = $this->makePlatformOwner();
        $this->failed(
            'App\\Jobs\\SendQueuedEmail', 'default',
            "RuntimeException: could not reach sara@example.com on +966512345678 via https://api.test/x?token=abcDEF123456 with sk-live-abcdefghijklmnop1234 in /var/www/app/Jobs/X.php:12\n#0 trace",
            null,
            ',"data":{"commandName":"App\\\\Jobs\\\\SendQueuedEmail","command":"O:20:\\"Customer Name Secret\\""}',
        );

        $json = $this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health')->assertOk()->getContent();

        foreach (['sara@example.com', '512345678', 'abcDEF123456', 'sk-live', 'Customer Name Secret', '/var/www', 'payload', 'commandName'] as $leak) {
            $this->assertStringNotContainsString($leak, $json, "leaked: {$leak}");
        }
    }

    public function test_a_displayname_shaped_by_a_payload_cannot_print_markup_or_a_path(): void
    {
        $owner = $this->makePlatformOwner();
        $this->failed('<script>alert(1)</script>', 'default', 'Boom');

        $data = $this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health')->assertOk()->json('data');

        $this->assertSame('unknown', $data['classes'][0]['job']);
    }

    public function test_depth_is_unknown_not_zero_when_redis_cannot_be_read(): void
    {
        $owner = $this->makePlatformOwner();

        $queues = $this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health')->assertOk()->json('data.queues');

        $this->assertNotEmpty($queues);
        $this->assertNull($queues[0]['waiting']);
        $this->assertNull($queues[0]['oldest_age_seconds']);
    }

    public function test_depth_and_oldest_wait_come_through_when_the_probe_can_read(): void
    {
        $owner = $this->makePlatformOwner();
        $this->app->instance(QueueDepthProbe::class, new class extends QueueDepthProbe
        {
            public function read(array $queues): ?array
            {
                return ['heavy' => ['waiting' => 7, 'delayed' => 1, 'reserved' => 2, 'oldest_age_seconds' => 340, 'oldest_job' => 'SendQueuedEmail', 'oldest_attempts' => 3]];
            }
        });

        $queues = collect($this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health')->assertOk()->json('data.queues'));
        $heavy = $queues->firstWhere('name', 'heavy');

        $this->assertSame(7, $heavy['waiting']);
        $this->assertSame(340, $heavy['oldest_age_seconds']);
        $this->assertSame('SendQueuedEmail', $heavy['oldest_job']);
        $this->assertSame(3, $heavy['oldest_attempts']);
        $this->assertNull($queues->firstWhere('name', 'default')['waiting']);
    }

    public function test_an_empty_table_is_an_empty_board_not_an_error(): void
    {
        $owner = $this->makePlatformOwner();

        $data = $this->actingAs($owner)->getJson('/api/v1/super-admin/queue-health')->assertOk()->json('data');

        $this->assertSame([], $data['classes']);
        $this->assertSame(0, $data['totals']['failed_24h']);
        $this->assertNull($data['worker_heartbeat_age_seconds']);
    }

    public function test_retry_needs_the_owner_and_an_explicit_confirm_and_is_audited_without_a_payload(): void
    {
        Queue::fake();
        $t = $this->provisionTenant('Queue Co');
        $owner = $this->makePlatformOwner();
        $this->failed('App\\Jobs\\SendQueuedEmail', 'default', 'RuntimeException: boom', null, ',"data":{"phone":"+966500000000"}');
        $this->failed('App\\Jobs\\SyncSheetSource', 'default', 'RuntimeException: other');
        $body = ['queue' => 'default', 'job' => 'SendQueuedEmail'];

        // A workspace, admin included, never reaches it: 404, and nothing was retried.
        $this->actingAs($t['admin'])->postJson('/api/v1/super-admin/queue-health/retry', $body + ['confirm' => true])->assertNotFound();
        $this->assertSame(2, DB::table('failed_jobs')->count());

        $this->actingAs($owner)->postJson('/api/v1/super-admin/queue-health/retry', $body)->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/v1/super-admin/queue-health/retry', ['queue' => 'default', 'job' => '../x', 'confirm' => true])->assertStatus(422);
        $this->assertSame(2, DB::table('failed_jobs')->count());

        $res = $this->actingAs($owner)->postJson('/api/v1/super-admin/queue-health/retry', $body + ['confirm' => true])->assertOk();
        $this->assertSame(1, $res->json('data.retried'));
        // Only that class left the failed list; the other is untouched.
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $log = PlatformAuditLog::where('action', 'queue.retry')->first();
        $this->assertNotNull($log);
        $this->assertSame(1, $log->changes['retried']);
        $this->assertStringNotContainsString('+966500000000', json_encode($log->changes));
    }
}
