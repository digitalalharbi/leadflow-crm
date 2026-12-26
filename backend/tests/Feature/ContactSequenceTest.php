<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationEngine;
use App\Domain\Sequences\ContactSequenceEngine;
use App\Enums\Role;
use App\Events\LeadCreated;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Models\AutomationRule;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\Project;
use App\Models\TenantSetting;
use App\Models\User;
use App\Notifications\SlaBreachNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The contact-attempt sequence: assign, follow-up timing, escalation, stop after a reply, a refusal or a close, a
 * safe retry, nothing sent on a channel that is off, and never two runs or two reminders for one lead.
 *
 * Tenant isolation: workspace B cannot read, retry or change workspace A's sequence or runs
 * (`test_another_workspace_cannot_see_or_retry_this_workspaces_runs`).
 */
class ContactSequenceTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private User $rep;

    private ContactSequenceEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Seq A');
        $this->b = $this->provisionTenant('Seq B');
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
        $this->rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->engine = app(ContactSequenceEngine::class);
    }

    private function sequence(array $o = [], ?array $t = null): ContactSequence
    {
        return $this->asTenant(($t ?? $this->a)['tenant'], fn () => ContactSequence::create(array_merge([
            'name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [180, 1440], 'max_attempts' => 3,
            'working_hours_only' => false, 'missed_grace_minutes' => 60, 'max_missed' => 2,
        ], $o)));
    }

    private function lead(array $o = []): Lead
    {
        return $this->asTenant($this->a['tenant'], fn () => Lead::create(array_merge([
            'full_name' => 'سعد', 'phone_normalized' => '+9665000'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $this->rep->id,
        ], $o)));
    }

    /** One more "no answer" from the rep, stamped so each is its own moment. */
    private function noAnswer(Lead $lead, int $n): void
    {
        $this->asTenant($this->a['tenant'], function () use ($lead, $n) {
            $lead->forceFill(['last_contact_at' => now()->addSeconds($n)])->saveQuietly();
            $this->engine->outcome($lead->fresh(), 'no_answer');
        });
    }

    private function runOf(Lead $lead): ?ContactSequenceRun
    {
        return $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->where('lead_id', $lead->id)->latest('id')->first());
    }

    private function pending(Lead $lead)
    {
        return $this->asTenant($this->a['tenant'], fn () => FollowUp::query()->where('lead_id', $lead->id)->where('status', 'pending')->get());
    }

    public function test_nothing_starts_until_the_sequence_is_switched_on(): void
    {
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $this->assertNull($this->runOf($lead));

        $this->sequence(['is_enabled' => false]);
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $this->assertNull($this->runOf($lead));
    }

    public function test_an_accepted_lead_gets_one_run_and_one_first_follow_up_for_its_owner(): void
    {
        $this->sequence();
        $lead = $this->lead();

        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        $run = $this->runOf($lead);
        $this->assertSame('active', $run->status);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->where('lead_id', $lead->id)->count()));

        $pending = $this->pending($lead);
        $this->assertCount(1, $pending);
        $this->assertSame($this->rep->id, $pending->first()->assigned_to);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $pending->first()->due_at->timestamp, 5);
    }

    public function test_a_new_owner_takes_the_open_follow_up_with_the_lead(): void
    {
        $this->sequence();
        $lead = $this->lead(['assigned_to' => null]);
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $other = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->asTenant($this->a['tenant'], function () use ($lead, $other) {
            $lead->forceFill(['assigned_to' => $other->id])->saveQuietly();
            $this->engine->start($lead->fresh());
        });

        $this->assertSame($other->id, $this->pending($lead)->first()->assigned_to);
        $this->assertCount(1, $this->pending($lead));
    }

    public function test_each_unanswered_call_moves_the_one_follow_up_by_the_chosen_gap(): void
    {
        $this->sequence();
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        // The outcome recorder books its own three-hour reminder; the sequence's gap replaces it, never adds to it.
        $this->asTenant($this->a['tenant'], fn () => FollowUp::query()->where('lead_id', $lead->id)->update(['due_at' => now()->addHours(3)]));

        $this->noAnswer($lead, 1);
        $this->assertSame(1, $this->runOf($lead)->attempts);
        $this->assertCount(1, $this->pending($lead));
        $this->assertEqualsWithDelta(now()->addMinutes(180)->timestamp, $this->pending($lead)->first()->due_at->timestamp, 5);

        $this->noAnswer($lead, 2);
        $this->assertSame(2, $this->runOf($lead)->attempts);
        $this->assertCount(1, $this->pending($lead));
        $this->assertEqualsWithDelta(now()->addMinutes(1440)->timestamp, $this->pending($lead)->first()->due_at->timestamp, 5);
    }

    public function test_the_same_recorded_outcome_twice_counts_once(): void
    {
        // The engine keys an attempt on the whole second of last_contact_at; two now() calls straddling a second boundary would be two outcomes.
        $this->travelTo(now()->startOfSecond()->addMilliseconds(100));
        $this->sequence();
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        // Both calls must carry the same moment, or a second ticking between them makes them two outcomes.
        $this->freezeTime();

        $this->noAnswer($lead, 7);
        $this->noAnswer($lead, 7);

        $this->assertSame(1, $this->runOf($lead)->attempts);
    }

    public function test_the_last_attempt_exhausts_the_run_and_tells_the_manager_once(): void
    {
        Notification::fake();
        Event::fake([LeadSignal::class]);
        $this->sequence(['max_attempts' => 3]);
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        foreach ([1, 2, 3] as $n) {
            $this->noAnswer($lead, $n);
        }

        $run = $this->runOf($lead);
        $this->assertSame('exhausted', $run->status);
        $this->assertSame('attempts', $run->stop_reason);
        $this->assertCount(0, $this->pending($lead));
        Notification::assertSentTo($this->a['admin'], SlaBreachNotification::class, fn ($n) => $n->stage === SlaBreachNotification::EXHAUSTED && $n->attempts === 3);
        Event::assertDispatched(LeadSignal::class, fn (LeadSignal $e) => $e->name() === 'lead.contact_exhausted');
        $this->assertSame(1, collect(Notification::sent($this->a['admin'], SlaBreachNotification::class))->count());

        // A fourth, stale call does nothing to a finished run.
        $this->noAnswer($lead, 4);
        $this->assertSame(3, $this->runOf($lead)->attempts);
    }

    public function test_reaching_the_customer_completes_it_and_a_spoken_call_never_escalates(): void
    {
        Notification::fake();
        $this->sequence();
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $this->noAnswer($lead, 1);

        $this->asTenant($this->a['tenant'], fn () => $this->engine->outcome($lead->fresh(), 'interested'));

        $this->assertSame('completed', $this->runOf($lead)->status);
        $this->assertSame('reached', $this->runOf($lead)->stop_reason);
        $this->assertCount(0, $this->pending($lead));
        Notification::assertNothingSent();
    }

    public function test_it_stops_after_a_reply_a_refusal_a_close_and_a_wrong_number(): void
    {
        $this->sequence();

        foreach (['replied' => fn ($l) => $this->engine->stopFor($l, 'replied'),
            'consent_revoked' => fn ($l) => $this->engine->stopFor($l, 'consent_revoked'),
            'closed' => fn ($l) => $this->engine->stopFor($l, 'closed'),
            'invalid' => fn ($l) => $this->engine->outcome($l, 'invalid'),
            'not_interested' => fn ($l) => $this->engine->outcome($l, 'not_interested')] as $reason => $stop) {
            $lead = $this->lead();
            $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
            $this->assertCount(1, $this->pending($lead));

            $this->asTenant($this->a['tenant'], fn () => $stop($lead->fresh()));

            $run = $this->runOf($lead);
            $this->assertSame('stopped', $run->status, $reason);
            $this->assertSame($reason, $run->stop_reason);
            $this->assertCount(0, $this->pending($lead), $reason);
        }
    }

    public function test_the_events_the_product_already_fires_drive_it(): void
    {
        $this->sequence();
        $lead = $this->lead();

        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $this->engine->onEvent(new LeadCreated($lead));
            $lead->forceFill(['last_contact_at' => now()])->saveQuietly();
            $this->engine->onEvent(new LeadOutcomeRecorded($lead->fresh(), 'no_answer', $this->rep));
        });
        $this->assertSame(1, $this->runOf($lead)->attempts);

        $this->asTenant($this->a['tenant'], fn () => $this->engine->onEvent(new LeadReplied($lead->fresh())));
        $this->assertSame('stopped', $this->runOf($lead)->status);
        $this->assertSame('replied', $this->runOf($lead)->stop_reason);
    }

    public function test_switching_the_sequence_off_lets_every_lead_go(): void
    {
        $sequence = $this->sequence();
        $one = $this->lead();
        $two = $this->lead();
        $this->asTenant($this->a['tenant'], function () use ($one, $two) {
            $this->engine->start($one);
            $this->engine->start($two);
        });

        $this->actingAs($this->a['admin'])->putJson('/api/v1/automation/sequence', ['is_enabled' => false])->assertOk()->assertJsonPath('data.sequence.is_enabled', false);

        $this->assertSame('rule_disabled', $this->runOf($one)->stop_reason);
        $this->assertSame('rule_disabled', $this->runOf($two)->stop_reason);
        $this->assertCount(0, $this->pending($one));
        $this->assertFalse($sequence->fresh()->is_enabled);
    }

    public function test_a_step_nobody_acted_on_is_missed_and_the_manager_hears_once(): void
    {
        Notification::fake();
        $this->sequence(['missed_grace_minutes' => 60, 'max_missed' => 3]);
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        // Not yet late: nothing.
        $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));
        $this->assertSame(0, $this->runOf($lead)->missed);

        $this->travelTo(now()->addMinutes(15 + 61));
        $counts = $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));
        $this->assertSame(1, $counts['missed']);
        $this->assertSame(1, $this->runOf($lead)->missed);
        Notification::assertSentToTimes($this->a['admin'], SlaBreachNotification::class, 1);

        // The same sweep again finds nothing due and announces nothing.
        $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));
        Notification::assertSentToTimes($this->a['admin'], SlaBreachNotification::class, 1);
        $this->assertCount(1, $this->pending($lead));
    }

    public function test_too_many_missed_steps_exhaust_the_run(): void
    {
        Notification::fake();
        $this->sequence(['gaps' => [10], 'max_missed' => 2, 'missed_grace_minutes' => 5]);
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        $this->travelTo(now()->addMinutes(30));
        $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));
        $this->travelTo(now()->addMinutes(60));
        $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));

        $this->assertSame('exhausted', $this->runOf($lead)->status);
        $this->assertSame('missed', $this->runOf($lead)->stop_reason);
    }

    public function test_the_sweep_closes_a_run_whose_lead_was_closed_behind_its_back(): void
    {
        $this->sequence();
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $this->asTenant($this->a['tenant'], fn () => $lead->forceFill(['status' => 'invalid'])->saveQuietly());

        $counts = $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));

        $this->assertSame(1, $counts['stopped']);
        $this->assertSame('closed', $this->runOf($lead)->stop_reason);
    }

    public function test_a_failing_step_backs_off_then_is_retried_by_hand_safely(): void
    {
        $this->sequence();
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $run = $this->runOf($lead);

        // Four failures in a row: the backoff is 5, 30, 180 minutes and then the run is marked failed.
        $this->asTenant($this->a['tenant'], function () use ($run) {
            $fail = new \ReflectionMethod($this->engine, 'fail');
            foreach ([1, 2, 3, 4] as $i) {
                $fail->invoke($this->engine, ContactSequenceRun::find($run->id), new \RuntimeException('boom '.$i));
            }
        });

        $failed = $this->runOf($lead);
        $this->assertSame('failed', $failed->status);
        $this->assertSame(4, $failed->failures);
        $this->assertSame('boom 4', $failed->last_error);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/automation/sequence/runs/{$failed->uuid}/retry")->assertOk();
        $retried = $this->runOf($lead);
        $this->assertSame('active', $retried->status);
        $this->assertSame(0, $retried->failures);

        // Nothing left to retry: the second press is refused rather than doing it again.
        $this->actingAs($this->a['admin'])->postJson("/api/v1/automation/sequence/runs/{$failed->uuid}/retry")->assertStatus(422);
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->where('lead_id', $lead->id)->count()));
    }

    public function test_the_wait_stays_inside_working_hours(): void
    {
        $this->asTenant($this->a['tenant'], fn () => TenantSetting::query()->first()->forceFill([
            'timezone' => 'Asia/Riyadh', 'work_days' => [7, 1, 2, 3, 4], 'work_starts_at' => '09:00', 'work_ends_at' => '18:00',
        ])->save());
        $this->sequence(['working_hours_only' => true, 'first_due_minutes' => 15]);

        // Friday night, Riyadh: closed until Sunday 09:00.
        $this->travelTo(Carbon::parse('2026-12-25 22:00', 'Asia/Riyadh'));
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        $due = $this->pending($lead)->first()->due_at->setTimezone('Asia/Riyadh');
        $this->assertSame('2026-12-27 09:00', $due->format('Y-m-d H:i'));
    }

    public function test_a_channel_that_is_off_sends_nothing_and_the_person_still_has_the_task(): void
    {
        $this->sequence();
        $this->asTenant($this->a['tenant'], fn () => AutomationRule::create([
            'name' => 'واتساب بعد عدم الرد', 'trigger' => 'lead.outcome_recorded', 'is_enabled' => true,
            'conditions' => [['field' => 'last_outcome', 'operator' => 'equals', 'value' => 'no_answer']],
            'actions' => [['type' => 'send_whatsapp', 'purpose' => 'reminder']],
        ]));
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $lead->forceFill(['last_contact_at' => now()])->saveQuietly();
            app(AutomationEngine::class)->handle(new LeadOutcomeRecorded($lead->fresh(), 'no_answer', $this->rep));
            $this->engine->outcome($lead->fresh(), 'no_answer');
        });

        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => LeadMessage::query()->where('lead_id', $lead->id)->where('direction', 'outbound')->count()));
        $this->assertSame(1, $this->runOf($lead)->attempts);
        $this->assertCount(1, $this->pending($lead));
    }

    public function test_the_api_saves_a_sequence_with_a_new_version_when_its_behaviour_changes(): void
    {
        $admin = $this->actingAs($this->a['admin']);

        $first = $admin->putJson('/api/v1/automation/sequence', ['is_enabled' => true, 'gaps' => [60, 240], 'max_attempts' => 4, 'working_hours_only' => false])
            ->assertOk()->json('data.sequence');
        $this->assertSame([60, 240], $first['gaps']);
        $this->assertSame(1, $first['version']);

        $admin->putJson('/api/v1/automation/sequence', ['max_attempts' => 6])->assertOk()->assertJsonPath('data.sequence.version', 2);
        $admin->putJson('/api/v1/automation/sequence', ['is_enabled' => false])->assertOk()->assertJsonPath('data.sequence.version', 2);

        $admin->putJson('/api/v1/automation/sequence', ['max_attempts' => 0])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['gaps' => [1]])->assertStatus(422);
        $this->actingAs($this->rep)->putJson('/api/v1/automation/sequence', ['is_enabled' => true])->assertForbidden();
    }

    public function test_a_project_sequence_overrides_the_workspace_default(): void
    {
        $project = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'برج']));
        $this->sequence(['first_due_minutes' => 15]);
        $this->sequence(['project_id' => $project->id, 'first_due_minutes' => 120]);

        $inProject = $this->lead(['project_id' => $project->id]);
        $outside = $this->lead();
        $this->asTenant($this->a['tenant'], function () use ($inProject, $outside) {
            $this->engine->start($inProject);
            $this->engine->start($outside);
        });

        $this->assertEqualsWithDelta(now()->addMinutes(120)->timestamp, $this->pending($inProject)->first()->due_at->timestamp, 5);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $this->pending($outside)->first()->due_at->timestamp, 5);

        $show = $this->actingAs($this->a['admin'])->getJson('/api/v1/automation/sequence?project='.$project->uuid)->assertOk();
        $show->assertJsonPath('data.sequence.first_due_minutes', 120)->assertJsonPath('data.inherits_default', false);
        $this->assertSame(1, $show->json('data.stats.active'));
    }

    public function test_another_workspace_cannot_see_or_retry_this_workspaces_runs(): void
    {
        $this->sequence(['gaps' => [60]]);
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
        $run = $this->runOf($lead);
        $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->whereKey($run->id)->update(['failures' => 2]));

        $this->actingAs($this->b['admin'])->postJson("/api/v1/automation/sequence/runs/{$run->uuid}/retry")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/sequence/runs')->assertOk()->json('data.runs'));
        $this->assertSame(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/sequence')->assertOk()->json('data.stats.active'));

        // B's own sequence is its own: A's stays as it was.
        $this->actingAs($this->b['admin'])->putJson('/api/v1/automation/sequence', ['is_enabled' => true, 'gaps' => [999]])->assertOk();
        $this->assertSame([60], $this->asTenant($this->a['tenant'], fn () => ContactSequence::query()->first()->gaps));
    }
}
