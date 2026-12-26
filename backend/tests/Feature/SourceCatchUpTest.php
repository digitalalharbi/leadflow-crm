<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadFeedUpdate;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Jobs\RunSourceCatchup;
use App\Models\Integration;
use App\Models\IntegrationCatchup;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Services\Integrations\LeadPuller;
use App\Services\Integrations\SourceCatchUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A retrospective read of a source since a chosen date: only that window, idempotent on the platform's own id, resumable
 * from a checkpoint, with the source's numbers before and after, and never touching the live sync's state.
 * Fake platform replies only; AWAITING_CREDENTIALS for every real provider.
 */
class SourceCatchUpTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        // What a new lead sets off (alerts, automation) is not what is under test; and it keeps the file independent of the event serialiser.
        Event::fake([LeadCreated::class, LeadAssigned::class, LeadFeedUpdate::class, LeadOutcomeRecorded::class, LeadQualified::class, LeadReplied::class, LeadSignal::class, LeadStageChanged::class]);
        $this->a = $this->provisionTenant('Catch A');
        $this->b = $this->provisionTenant('Catch B');
    }

    private function source(array $t, string $provider = 'tiktok', array $attributes = []): Integration
    {
        return $this->asTenant($t['tenant'], fn () => Integration::create($attributes + [
            'provider' => $provider, 'name' => 'مصدر', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok', 'advertiser_id' => 'adv'], 'config' => ['page_id' => 'p1'],
        ]));
    }

    private function row(string $id, int $daysAgo, string $phone): array
    {
        return ['lead_id' => $id, 'name' => 'عميل '.$id, 'phone_number' => $phone, 'create_time' => now()->subDays($daysAgo)->getTimestamp()];
    }

    private function fakeRows(array $rows): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => $rows]])]);
    }

    private function catchup(array $t, Integration $i, int $sinceDays, array $attributes = []): IntegrationCatchup
    {
        return $this->asTenant($t['tenant'], fn () => IntegrationCatchup::create($attributes + [
            'integration_id' => $i->id, 'since_at' => now()->subDays($sinceDays)->startOfDay(), 'status' => IntegrationCatchup::QUEUED,
        ]));
    }

    private function leads(array $t): int
    {
        return Lead::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->count();
    }

    public function test_it_takes_only_the_window_and_reports_before_and_after(): void
    {
        $i = $this->source($this->a);
        $this->fakeRows([$this->row('old', 60, '0500000001'), $this->row('in1', 20, '0500000002'), $this->row('in2', 10, '0500000003')]);

        $done = app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30));

        $this->assertSame(IntegrationCatchup::DONE, $done->status);
        $this->assertSame(2, $done->fetched, 'the row older than the chosen date is not read');
        $this->assertSame(2, $done->created);
        $this->assertSame(2, $this->leads($this->a));
        $this->assertSame(0, $done->before_counts['leads']);
        $this->assertSame(2, $done->after_counts['leads']);
        $this->assertNotNull($done->checkpoint_at);
        $this->assertSame(now()->subDays(10)->toDateString(), $done->checkpoint_at->toDateString());
    }

    public function test_running_the_same_window_twice_never_double_counts(): void
    {
        $i = $this->source($this->a);
        $rows = [$this->row('x1', 20, '0500000011'), $this->row('x2', 15, '0500000012')];
        $this->fakeRows($rows);
        app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30));

        $second = app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30));

        $this->assertSame(0, $second->created);
        $this->assertSame(2, $second->skipped, 'taken by the platform\'s own id, not read in again');
        $this->assertSame(2, $this->leads($this->a));
        $this->assertSame(2, LeadSourceEvent::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame($second->before_counts, $second->after_counts);
    }

    public function test_a_refused_read_fails_the_catchup_but_leaves_the_live_sync_alone(): void
    {
        $i = $this->source($this->a);
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40100, 'message' => 'secret detail tok'])]);

        $failed = app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30));

        $this->assertSame(IntegrationCatchup::FAILED, $failed->status);
        $this->assertSame('token_refused', $failed->last_error, 'a reason code, never the platform\'s words');
        $fresh = Integration::withoutGlobalScopes()->find($i->id);
        $this->assertSame(0, (int) $fresh->consecutive_failures);
        $this->assertNull($fresh->next_attempt_at);
        $this->assertNull($fresh->last_error);
        $this->assertNull($fresh->last_synced_at);
        $this->assertSame(Integration::CONNECTED, $fresh->status);
    }

    public function test_a_resume_starts_from_its_checkpoint_not_from_the_chosen_date(): void
    {
        $i = $this->source($this->a);
        $this->fakeRows([$this->row('r1', 25, '0500000021'), $this->row('r2', 12, '0500000022'), $this->row('r3', 5, '0500000023')]);
        $catchup = $this->catchup($this->a, $i, 30, ['status' => IntegrationCatchup::FAILED, 'checkpoint_at' => now()->subDays(12), 'attempts' => 1, 'created' => 1, 'before_counts' => ['events' => 0, 'leads' => 0]]);

        $done = app(SourceCatchUp::class)->run($catchup);

        $this->assertSame(2, $done->fetched, 'the day of slack before the checkpoint, and after; the earlier row is not read again');
        $this->assertSame(2, $done->attempts);
        $this->assertSame(3, $done->created, 'earlier pass 1 + this pass 2');
        $this->assertSame(0, $done->before_counts['leads'], 'the before is the first pass\'s, kept');
    }

    public function test_it_never_moves_the_checkpoint_backwards(): void
    {
        $i = $this->source($this->a);
        $this->fakeRows([$this->row('b1', 20, '0500000031')]);
        $future = now()->subDay();
        $done = app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30, ['checkpoint_at' => $future, 'status' => IntegrationCatchup::RUNNING]));

        $this->assertTrue($done->checkpoint_at->gte($future->copy()->subSecond()));
    }

    public function test_the_api_starts_one_catchup_and_refuses_a_second_while_it_runs(): void
    {
        Queue::fake();
        $i = $this->source($this->a);
        $since = now()->subDays(14)->toDateString();

        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups", ['since' => $since])->assertStatus(202)->assertJsonPath('data.status', 'queued');
        Queue::assertPushed(RunSourceCatchup::class, 1);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups", ['since' => $since])->assertStatus(409);
        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups", ['since' => 'tomorrow'])->assertStatus(422);
        $this->actingAs($this->a['admin'])->getJson("/api/v1/integrations/{$i->uuid}/catch-ups")->assertOk()->assertJsonPath('data.supported', true)->assertJsonCount(1, 'data.catchups');
    }

    public function test_a_source_that_cannot_be_read_back_by_date_is_refused(): void
    {
        Queue::fake();
        $snap = $this->source($this->a, 'snapchat', ['credentials' => ['hmac_secrets' => ['s']], 'config' => []]);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$snap->uuid}/catch-ups", ['since' => now()->subDays(3)->toDateString()])->assertStatus(422);
        $this->actingAs($this->a['admin'])->getJson("/api/v1/integrations/{$snap->uuid}/catch-ups")->assertJsonPath('data.supported', false);
        Queue::assertNothingPushed();
    }

    public function test_a_stalled_catchup_can_be_resumed_but_a_live_one_cannot(): void
    {
        Queue::fake();
        $i = $this->source($this->a);
        $live = $this->catchup($this->a, $i, 30, ['status' => IntegrationCatchup::RUNNING]);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups/{$live->uuid}/resume")->assertStatus(409);

        IntegrationCatchup::withoutGlobalScopes()->whereKey($live->id)->update(['updated_at' => now()->subMinutes(IntegrationCatchup::STALL_MINUTES + 5)]);
        $this->actingAs($this->a['admin'])->getJson("/api/v1/integrations/{$i->uuid}/catch-ups")->assertJsonPath('data.catchups.0.status', 'stalled');
        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups/{$live->uuid}/resume")->assertStatus(202);
        Queue::assertPushed(RunSourceCatchup::class, 1);
    }

    public function test_tenant_b_cannot_see_start_or_resume_tenant_a_catchups(): void
    {
        Queue::fake();
        $i = $this->source($this->a);
        $c = $this->catchup($this->a, $i, 30, ['status' => IntegrationCatchup::FAILED]);
        $mine = $this->source($this->b);

        $this->actingAs($this->b['admin'])->getJson("/api/v1/integrations/{$i->uuid}/catch-ups")->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups", ['since' => now()->subDays(3)->toDateString()])->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups/{$c->uuid}/resume")->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/integrations/{$mine->uuid}/catch-ups/{$c->uuid}/resume")->assertNotFound();
        $this->actingAs($this->b['admin'])->getJson("/api/v1/integrations/{$mine->uuid}/catch-ups")->assertOk()->assertJsonCount(0, 'data.catchups');
        Queue::assertNothingPushed();
    }

    public function test_a_catchup_in_one_workspace_writes_leads_only_there(): void
    {
        $i = $this->source($this->a);
        $this->source($this->b);
        $this->fakeRows([$this->row('iso1', 5, '0500000041')]);

        app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30));

        $this->assertSame(1, $this->leads($this->a));
        $this->assertSame(0, $this->leads($this->b));
    }

    public function test_a_job_that_dies_leaves_the_row_failed_with_its_checkpoint(): void
    {
        $i = $this->source($this->a);
        $c = $this->catchup($this->a, $i, 30, ['status' => IntegrationCatchup::RUNNING, 'checkpoint_at' => now()->subDays(3)]);

        (new RunSourceCatchup($this->a['tenant']->id, $c->id))->failed(new \RuntimeException('could not reach sara@customer.test'));

        $row = IntegrationCatchup::withoutGlobalScopes()->find($c->id);
        $this->assertSame(IntegrationCatchup::FAILED, $row->status);
        $this->assertSame('worker_stopped', $row->last_error);
        $this->assertNotNull($row->checkpoint_at);
    }

    public function test_a_pass_whose_rows_do_not_add_up_is_never_closed_as_done_and_no_other_workspace_can_resume_it(): void
    {
        Queue::fake();
        $i = $this->source($this->a);
        $this->mock(LeadPuller::class, fn ($m) => $m->shouldReceive('pull')->once()->andReturn([
            'error' => null, 'fetched' => 5, 'processed' => 5, 'created' => 2, 'duplicates' => 1, 'skipped' => 1, 'rejected' => 0, 'failed' => 0,
            'updated' => 0, 'pages' => 1, 'latest_at' => null,
        ]));

        $row = app(SourceCatchUp::class)->run($this->catchup($this->a, $i, 30));

        $this->assertSame(IntegrationCatchup::UNRECONCILED, $row->status);
        $this->assertSame('coverage_gap', $row->last_error);

        $shown = $this->actingAs($this->a['admin'])->getJson("/api/v1/integrations/{$i->uuid}/catch-ups")->assertOk()->json('data.catchups.0');
        $this->assertSame('unreconciled', $shown['status']);
        $this->assertFalse($shown['reconciled']);

        $this->actingAs($this->b['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups/{$row->uuid}/resume")->assertNotFound();
        $this->actingAs($this->a['admin'])->postJson("/api/v1/integrations/{$i->uuid}/catch-ups/{$row->uuid}/resume")->assertStatus(202);
    }
}
