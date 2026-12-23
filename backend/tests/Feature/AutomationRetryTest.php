<?php

namespace Tests\Feature;

use App\Domain\Automation\ActionLog;
use App\Domain\Automation\Retries;
use App\Jobs\RunScheduledAction;
use App\Models\AutomationActionLog;
use App\Models\Lead;
use App\Models\ScheduledAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A step that failed for a reason time can fix is tried again by itself, with a growing wait and a trail;
 * one that failed for any other reason is not, and the managers hear about it.
 */
class AutomationRetryTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([RunScheduledAction::class]);
        $this->t = $this->provisionTenant('Retry Co');
    }

    private function lead(string $status = 'contacted'): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create([
            'full_name' => 'سعد', 'phone' => '0551234567', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => $status,
        ]));
    }

    private function failStep(Lead $lead, string $why, array $action = ['type' => 'send_whatsapp', 'purpose' => 'reminder']): AutomationActionLog
    {
        return $this->asTenant($this->t['tenant'], function () use ($lead, $why, $action) {
            app(ActionLog::class)->fromResult($lead, null, 'lead.no_reply', $action + ['rule_name' => 'متابعة'], ['ok' => false, 'description' => $why]);

            return AutomationActionLog::where('lead_id', $lead->id)->latest('id')->firstOrFail();
        });
    }

    private function alerts(): int
    {
        return DatabaseNotification::where('notifiable_id', $this->t['admin']->id)->get()->filter(fn ($n) => ($n->data['kind'] ?? null) === 'automation_failed')->count();
    }

    public function test_the_wait_grows_and_stops(): void
    {
        $this->assertSame(5, Retries::delayAfter(1));
        $this->assertSame(30, Retries::delayAfter(2));
        $this->assertSame(180, Retries::delayAfter(3));
        $this->assertNull(Retries::delayAfter(4));
    }

    public function test_only_what_time_can_fix_is_retryable(): void
    {
        foreach (['API error 503: provider unavailable', 'request timed out', 'Too many messages to this lead.'] as $why) {
            $this->assertTrue(Retries::isRetryable(Retries::groupOf($why)), $why);
        }

        foreach (['This lead has no email address.', "outside WhatsApp's 24-hour window", 'WhatsApp is not connected for this workspace.', 'This lead asked not to receive email.'] as $why) {
            $this->assertFalse(Retries::isRetryable(Retries::groupOf($why)), $why);
        }
    }

    public function test_a_provider_that_was_down_is_tried_again_in_five_minutes_and_nobody_is_alerted_yet(): void
    {
        $lead = $this->lead();
        $row = $this->failStep($lead, 'API error: provider unavailable (503)');

        $this->assertSame(AutomationActionLog::WAITING, $row->result);
        $this->assertSame(2, (int) $row->attempts);
        $this->assertSame('provider_error', $row->failure_group);
        $this->assertCount(1, $row->attempt_trail);
        $this->assertEqualsWithDelta(5, now()->diffInMinutes($row->next_retry_at, false), 1);

        $step = ScheduledAction::withoutGlobalScopes()->findOrFail($row->scheduled_action_id);
        $this->assertSame(ScheduledAction::PENDING, $step->status);
        $this->assertSame($lead->id, $step->lead_id);
        $this->assertSame($this->t['tenant']->id, $step->tenant_id);
        $this->assertSame(0, $this->alerts());
    }

    public function test_a_step_that_keeps_failing_ends_failed_after_the_last_try_and_the_managers_hear_once(): void
    {
        $lead = $this->lead();
        $row = $this->failStep($lead, 'timed out');

        foreach ([30, 180] as $expected) {
            $this->asTenant($this->t['tenant'], function () use ($row) {
                $row->refresh();
                app(ActionLog::class)->resolveScheduled($row->scheduled_action_id, $row->action, ['ok' => false, 'description' => 'timed out']);
            });
            $row->refresh();
            $this->assertSame(AutomationActionLog::WAITING, $row->result);
            $this->assertEqualsWithDelta($expected, now()->diffInMinutes($row->next_retry_at, false), 1);
        }

        $this->asTenant($this->t['tenant'], function () use ($row) {
            $row->refresh();
            app(ActionLog::class)->resolveScheduled($row->scheduled_action_id, $row->action, ['ok' => false, 'description' => 'timed out']);
        });
        $row->refresh();

        $this->assertSame(AutomationActionLog::FAILED, $row->result);
        $this->assertSame(Retries::MAX_ATTEMPTS, (int) $row->attempts);
        $this->assertCount(3, $row->attempt_trail);
        $this->assertNull($row->next_retry_at);
        $this->assertSame(1, $this->alerts());
    }

    public function test_a_retry_that_works_ends_completed_and_keeps_the_trail(): void
    {
        $row = $this->failStep($this->lead(), 'API error 502');

        $this->asTenant($this->t['tenant'], fn () => app(ActionLog::class)->resolveScheduled($row->scheduled_action_id, $row->action, ['ok' => true, 'description' => 'أُرسلت.', 'channel' => 'whatsapp']));
        $row->refresh();

        $this->assertSame(AutomationActionLog::COMPLETED, $row->result);
        $this->assertSame(2, (int) $row->attempts);
        $this->assertCount(1, $row->attempt_trail);
        $this->assertSame(0, $this->alerts());
    }

    public function test_what_time_cannot_fix_is_never_retried(): void
    {
        $row = $this->failStep($this->lead(), 'This lead has no email address.', ['type' => 'send_email', 'purpose' => 'reminder']);

        $this->assertSame(AutomationActionLog::FAILED, $row->result);
        $this->assertSame('invalid_number', $row->failure_group);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame(0, ScheduledAction::withoutGlobalScopes()->count());
        $this->assertSame(1, $this->alerts());
    }

    public function test_a_closed_lead_is_not_retried(): void
    {
        $row = $this->failStep($this->lead('won'), 'API error 503');

        $this->assertSame(AutomationActionLog::FAILED, $row->result);
        $this->assertSame(0, ScheduledAction::withoutGlobalScopes()->count());
    }

    public function test_a_lead_a_person_has_taken_over_is_not_retried(): void
    {
        $lead = $this->lead();
        $lead->forceFill(['automation_state' => Lead::AUTOMATION_HANDED_OFF])->saveQuietly();

        $row = $this->failStep($lead->fresh(), 'API error 503');

        $this->assertSame(AutomationActionLog::FAILED, $row->result);
    }

    /** Tenant isolation: another workspace's history never lists this workspace's retry, trail or lead. */
    public function test_another_workspace_cannot_see_the_retry(): void
    {
        $row = $this->failStep($this->lead(), 'API error 503');
        $other = $this->provisionTenant('Other Co');

        Sanctum::actingAs($other['admin']);
        $mine = $this->getJson('/api/v1/automation/history')->assertOk()->json('data.entries');
        $this->assertSame([], $mine);

        Sanctum::actingAs($this->t['admin']);
        $entries = $this->getJson('/api/v1/automation/history')->assertOk()->json('data.entries');
        $this->assertCount(1, $entries);
        $this->assertSame($row->uuid, $entries[0]['id']);
        $this->assertSame(2, $entries[0]['attempts']);
        $this->assertSame('provider_error', $entries[0]['failure_group']);
        $this->assertNotNull($entries[0]['next_retry_at']);
    }
}
