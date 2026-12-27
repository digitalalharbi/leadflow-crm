<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportAttachment;
use App\Domain\Reports\ReportSchedules;
use App\Models\EmailDelivery;
use App\Models\Lead;
use App\Models\ReportShare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** A schedule may attach the figures as csv or xlsx, built at send time from what a link holder could read, never stored. */
class ReportScheduleAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Alpha Co');
        $this->b = $this->provisionTenant('Beta Co');
        Carbon::setTestNow(Carbon::parse('2026-12-01 05:00:00', 'UTC'));
        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665511'.self::uniqueDigits(5), 'status' => 'new']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function share(array $who, array $data = []): array
    {
        return $this->actingAs($who['admin'])->postJson('/api/v1/report-shares', $data + ['name' => 'تقرير', 'template' => 'executive'])->assertCreated()->json('data.share');
    }

    private function schedule(array $share, array $data = [], ?array $who = null)
    {
        $response = $this->actingAs(($who ?? $this->a)['admin'])->postJson("/api/v1/report-shares/{$share['id']}/schedules", $data + ['frequency' => 'daily', 'recipients' => ['owner@example.test']]);

        // A member of the workspace gets the file; the approval of outside addresses is tested in ReportScheduleApprovalTest.
        if ($response->status() === 201) {
            $this->actingAs(($who ?? $this->a)['admin'])->postJson('/api/v1/report-schedules/'.$response->json('data.schedule.id').'/approve', ['recipients' => $response->json('data.schedule.recipients')])->assertOk();
        }

        return $response;
    }

    public function test_a_schedule_attaches_a_file_built_when_it_is_sent_and_never_stored(): void
    {
        $share = $this->share($this->a);
        $this->schedule($share, ['attach' => 'csv', 'recipients' => [$this->a['admin']->email]])->assertCreated()->assertJsonPath('data.schedule.attach', 'csv');

        Carbon::setTestNow(Carbon::parse('2026-12-02 06:00:00', 'UTC'));
        Log::spy();
        $this->asTenant($this->a['tenant'], fn () => app(ReportSchedules::class)->runDue());

        $delivery = EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->firstOrFail();
        $this->assertSame('csv', $delivery->attachment['format']);
        $this->assertStringNotContainsString('عميل', json_encode($delivery->getAttributes()));

        Log::shouldHaveReceived('info')->withArgs(fn ($m, $ctx = []) => $m === 'email.logged' && count($ctx['attachments'] ?? []) === 1 && str_ends_with($ctx['attachments'][0], '.csv'))->once();
    }

    public function test_a_report_with_a_password_or_without_the_switch_carries_no_file(): void
    {
        $locked = $this->share($this->a, ['password' => 'secret-1']);
        $this->schedule($locked, ['attach' => 'xlsx'])->assertStatus(422);
        $this->schedule($locked)->assertCreated()->assertJsonPath('data.schedule.attach', null);
        $this->schedule($this->share($this->a), ['attach' => 'pdf'])->assertStatus(422);

        $this->asTenant($this->a['tenant'], function () use ($locked) {
            $model = ReportShare::where('uuid', $locked['id'])->firstOrFail();
            $this->assertSame([], ReportAttachment::build(['share_id' => $model->id, 'format' => 'csv']));
        });
    }

    public function test_a_file_is_never_built_for_another_workspaces_report(): void
    {
        $alpha = $this->share($this->a);
        $id = $this->asTenant($this->a['tenant'], fn () => ReportShare::where('uuid', $alpha['id'])->value('id'));

        $this->assertCount(1, $this->asTenant($this->a['tenant'], fn () => ReportAttachment::build(['share_id' => $id, 'format' => 'xlsx'])));
        $this->assertSame([], $this->asTenant($this->b['tenant'], fn () => ReportAttachment::build(['share_id' => $id, 'format' => 'xlsx'])));
        $this->schedule($alpha, ['attach' => 'csv'], $this->b)->assertNotFound();
    }
}
