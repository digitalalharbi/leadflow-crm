<?php

namespace Tests\Feature;

use App\Domain\Qualification\QualificationEngine;
use App\Domain\Sequences\ContactSequenceEngine;
use App\Enums\QualificationStatus;
use App\Enums\Role;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\QualificationProfile;
use App\Notifications\SlaBreachNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The whole contact-to-qualified story, driven by the same events the product fires, with no AI and no WhatsApp:
 * a lead is assigned, the first follow-up lands on its owner, an unanswered call moves the one reminder by the chosen
 * gap, a team that lets it slip is escalated once, a reply or a refusal or a close stops it, a lead that qualifies
 * completes it, and nothing is ever booked twice.
 *
 * Tenant isolation: the run, the reminder and the escalation belong to the lead's workspace only
 * (`test_another_workspaces_lead_is_never_touched_by_this_sequence`).
 */
class ContactToQualifiedScenarioTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private ContactSequenceEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadQualified::class, LeadCreated::class, LeadSignal::class]);
        Notification::fake();
        config(['queue.default' => 'null']);
        $this->a = $this->provisionTenant('Story A');
        $this->b = $this->provisionTenant('Story B');
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
        $this->engine = app(ContactSequenceEngine::class);

        $this->asTenant($this->a['tenant'], function () {
            ContactSequence::create(['name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [180, 1440], 'max_attempts' => 3, 'working_hours_only' => false, 'missed_grace_minutes' => 60, 'max_missed' => 2]);
            QualificationProfile::create(['is_enabled' => true, 'min_matches' => 1, 'version' => 1, 'criteria' => app(QualificationEngine::class)->normalise([
                'reached' => ['enabled' => true, 'mode' => 'optional'], 'replied' => ['enabled' => false], 'budget' => ['enabled' => false], 'form_answers' => ['enabled' => false],
            ])]);
        });
    }

    private function lead(array $tenant, array $o = []): Lead
    {
        return $this->asTenant($tenant['tenant'], fn () => Lead::create($o + [
            'full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'new',
        ])->refresh());
    }

    private function noAnswer(Lead $lead, int $n, $rep): void
    {
        $this->asTenant($this->a['tenant'], function () use ($lead, $n, $rep) {
            $lead->forceFill(['last_contact_at' => now()->addSeconds($n)])->saveQuietly();
            $this->engine->onEvent(new LeadOutcomeRecorded($lead->fresh(), 'no_answer', $rep));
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

    public function test_assigned_called_missed_then_replied_and_qualified(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $lead = $this->lead($this->a);

        // 1. Assigned: one run, one reminder for the owner, due in fifteen minutes.
        $this->asTenant($this->a['tenant'], function () use ($lead, $rep) {
            $lead->forceFill(['assigned_to' => $rep->id])->saveQuietly();
            $this->engine->onEvent(new LeadAssigned($lead->fresh(), $rep, []));
        });
        $this->assertSame('active', $this->runOf($lead)->status);
        $this->assertCount(1, $this->pending($lead));
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $this->pending($lead)->first()->due_at->timestamp, 5);

        // 2. Nobody calls: after the grace the manager hears once, and sweeping again says nothing more.
        $this->travelTo(now()->addMinutes(80));
        $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));
        $this->asTenant($this->a['tenant'], fn () => $this->engine->sweep($this->a['tenant']));
        Notification::assertSentToTimes($this->a['admin'], SlaBreachNotification::class, 1);
        $this->assertCount(1, $this->pending($lead));

        // 3. The rep calls, no answer, twice (one replayed event counts once): the reminder moves by the gap.
        $this->noAnswer($lead, 1, $rep);
        $this->noAnswer($lead, 1, $rep);
        $this->assertSame(1, $this->runOf($lead)->attempts);
        $this->assertCount(1, $this->pending($lead));
        $this->assertEqualsWithDelta(now()->addMinutes(180)->timestamp, $this->pending($lead)->first()->due_at->timestamp, 5);

        // 4. The customer replies and the rules judge the lead qualified: the contact job completes, nothing stays open.
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $lead->forceFill(['first_contact_at' => now()])->saveQuietly();
            $this->engine->onEvent(new LeadReplied($lead->fresh()));
        });
        $this->assertSame('stopped', $this->runOf($lead)->status);
        $this->assertCount(0, $this->pending($lead));

        $this->asTenant($this->a['tenant'], fn () => app(QualificationEngine::class)->apply($lead->fresh()));
        $this->assertSame(QualificationStatus::Qualified, $lead->fresh()->qualification_status);
        $this->assertSame(1, $lead->fresh()->qualification_rule_version);
    }

    public function test_a_lead_that_qualifies_while_in_the_sequence_completes_it(): void
    {
        $lead = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));

        $this->asTenant($this->a['tenant'], fn () => $this->engine->onEvent(new LeadSignal($lead->fresh(), 'lead.qualification_changed', ['from' => null, 'to' => 'qualified'])));

        $this->assertSame('completed', $this->runOf($lead)->status);
        $this->assertSame('qualified', $this->runOf($lead)->stop_reason);
        $this->assertCount(0, $this->pending($lead));
    }

    public function test_a_refusal_a_close_and_a_not_suitable_each_stop_the_run_and_never_leave_a_reminder(): void
    {
        foreach ([
            fn (Lead $l) => new LeadSignal($l, 'lead.consent_revoked', ['channel' => 'whatsapp']),
            fn (Lead $l) => new LeadSignal($l, 'lead.qualification_changed', ['from' => null, 'to' => 'not_qualified']),
            fn (Lead $l) => new LeadSignal($l, 'lead.lost', []),
        ] as $i => $makeEvent) {
            $lead = $this->lead($this->a);
            $this->asTenant($this->a['tenant'], fn () => $this->engine->start($lead));
            $this->assertCount(1, $this->pending($lead), "case $i");

            $this->asTenant($this->a['tenant'], function () use ($lead, $makeEvent, $i) {
                if ($i === 2) {
                    $lead->forceFill(['status' => 'lost'])->saveQuietly();
                }
                $this->engine->onEvent($makeEvent($lead->fresh()));
            });

            $this->assertSame('stopped', $this->runOf($lead)->status, "case $i");
            $this->assertCount(0, $this->pending($lead), "case $i");
        }
    }

    public function test_starting_twice_and_the_scheduler_overlapping_never_double_book(): void
    {
        $lead = $this->lead($this->a);

        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $this->engine->start($lead);
            $this->engine->start($lead->fresh());
            $this->engine->onEvent(new LeadCreated($lead->fresh()));
        });

        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->where('lead_id', $lead->id)->count()));
        $this->assertCount(1, $this->pending($lead));
    }

    public function test_another_workspaces_lead_is_never_touched_by_this_sequence(): void
    {
        $theirs = $this->lead($this->b);

        $this->asTenant($this->b['tenant'], fn () => $this->engine->start($theirs));
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => ContactSequenceRun::query()->count()));

        $mine = $this->lead($this->a);
        $this->asTenant($this->a['tenant'], fn () => $this->engine->start($mine));
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => FollowUp::query()->count()));
        $this->assertSame(1, $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::query()->count()));
    }
}
