<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportSchedules;
use App\Models\EmailDelivery;
use App\Models\ReportSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A scheduled report goes to members of the workspace; an address outside it waits for a person's approval in Mohtam,
 * gets the link alone (no file), and one workspace's approval never reaches another's schedule.
 */
class ReportScheduleApprovalTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Approve A');
        $this->b = $this->provisionTenant('Approve B');
        Carbon::setTestNow(Carbon::parse('2026-12-01 05:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function create(array $who, array $recipients, array $extra = []): array
    {
        $share = $this->actingAs($who['admin'])->postJson('/api/v1/report-shares', ['name' => 'تقرير', 'template' => 'executive'])->assertCreated()->json('data.share');

        return $this->actingAs($who['admin'])->postJson("/api/v1/report-shares/{$share['id']}/schedules", ['frequency' => 'daily', 'send_hour' => 9, 'recipients' => $recipients] + $extra)->assertCreated()->json('data.schedule');
    }

    private function runDue(array $who): int
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 06:30:00', 'UTC'));

        return $this->asTenant($who['tenant'], fn () => app(ReportSchedules::class)->runDue());
    }

    private function sentTo(array $who): array
    {
        return EmailDelivery::withoutGlobalScopes()->where('tenant_id', $who['tenant']->id)->where('subject_type', 'report_schedule')->pluck('to_email')->all();
    }

    public function test_a_member_gets_it_and_an_outside_address_waits_until_approved_with_the_list_equal_to_the_count(): void
    {
        $member = $this->a['admin']->email;
        $schedule = $this->create($this->a, [$member, 'client@outside.test'], ['attach' => 'csv']);

        $this->assertSame([$member], $schedule['members']);
        $this->assertSame(['client@outside.test'], $schedule['pending']);

        $this->runDue($this->a);
        $this->assertSame([$member], $this->sentTo($this->a), 'the outside address got nothing');
        $this->assertSame('awaiting', $this->actingAs($this->a['admin'])->getJson('/api/v1/report-shares/'.$this->shareId($schedule).'/schedules')->json('data.schedules.0.last_status'));

        $approved = $this->actingAs($this->a['admin'])->postJson("/api/v1/report-schedules/{$schedule['id']}/approve", ['recipients' => ['client@outside.test']])->assertOk()->json('data.schedule');
        $this->assertSame([], $approved['pending']);

        Carbon::setTestNow(Carbon::parse('2026-12-03 06:30:00', 'UTC'));
        $this->asTenant($this->a['tenant'], fn () => app(ReportSchedules::class)->runDue());
        $deliveries = EmailDelivery::withoutGlobalScopes()->where('tenant_id', $this->a['tenant']->id)->where('subject_type', 'report_schedule')->orderBy('id')->get();
        $outside = $deliveries->firstWhere('to_email', 'client@outside.test');
        $this->assertNotNull($outside);
        $this->assertNull($outside->attachment, 'the outside address gets the link alone, never the file');
        $this->assertNotNull($deliveries->where('to_email', $member)->last()->attachment);
    }

    public function test_an_approval_cannot_add_a_recipient_and_goes_when_the_address_does(): void
    {
        $schedule = $this->create($this->a, ['one@outside.test']);
        $after = $this->actingAs($this->a['admin'])->postJson("/api/v1/report-schedules/{$schedule['id']}/approve", ['recipients' => ['one@outside.test', 'sneaky@outside.test']])->assertOk()->json('data.schedule');
        $this->assertSame([], $after['pending']);
        $this->assertNotContains('sneaky@outside.test', $after['recipients']);

        $swapped = $this->actingAs($this->a['admin'])->patchJson("/api/v1/report-schedules/{$schedule['id']}", ['recipients' => ['two@outside.test']])->assertOk()->json('data.schedule');
        $this->assertSame(['two@outside.test'], $swapped['pending']);
    }

    public function test_another_workspace_cannot_approve_and_its_own_member_is_not_treated_as_ours(): void
    {
        $schedule = $this->create($this->a, ['client@outside.test']);
        $this->actingAs($this->b['admin'])->postJson("/api/v1/report-schedules/{$schedule['id']}/approve", ['recipients' => ['client@outside.test']])->assertNotFound();

        // A member of workspace B is an outside address for workspace A.
        $other = $this->create($this->a, [$this->b['admin']->email]);
        $this->assertSame([$this->b['admin']->email], $other['pending']);
        $this->assertSame([], $this->sentTo($this->b));
    }

    private function shareId(array $schedule): string
    {
        return ReportSchedule::withoutGlobalScopes()->where('uuid', $schedule['id'])->firstOrFail()->share()->withoutGlobalScopes()->firstOrFail()->uuid;
    }
}
