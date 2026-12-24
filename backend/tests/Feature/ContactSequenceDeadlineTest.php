<?php

namespace Tests\Feature;

use App\Domain\Privacy\SuppressionList;
use App\Domain\Sequences\SequenceMessage;
use App\Domain\Sla\BusinessHours;
use App\Domain\Sla\FirstContactDeadline;
use App\Domain\Sla\SlaSweeper;
use App\Enums\Role;
use App\Models\ContactSequence;
use App\Models\ContactSequenceRun;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\SlaBreachNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Lane G2: the sequence's custom intervals and opt-out wording, the lead's own first-contact deadline on a
 * person's day, and the manager hearing once when it is missed.
 *
 * Tenant isolation: workspace B's managers are never told about workspace A's lead, B's sweep never touches A's
 * lead, and B cannot read A's sequence wording (`test_another_workspace_neither_hears_nor_reads`).
 */
class ContactSequenceDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private User $rep;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->provisionTenant('Deadline A');
        $this->b = $this->provisionTenant('Deadline B');
        $this->withoutJourney($this->a['tenant']);
        $this->withoutJourney($this->b['tenant']);
        $this->rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $this->manager = $this->makeUser($this->a['tenant'], Role::Manager);
        $this->a['tenant']->settings->forceFill(['first_contact_target_minutes' => 30, 'sla_escalate_after_minutes' => 0, 'sla_remind_after_minutes' => 0, 'sla_reassign_after_minutes' => 0])->save();
        $this->b['tenant']->settings->forceFill(['first_contact_target_minutes' => 30])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(array $tenant, int $ageMinutes, array $o = [], ?User $owner = null): Lead
    {
        return $this->asTenant($tenant['tenant'], function () use ($ageMinutes, $o, $owner) {
            $lead = Lead::create(array_merge([
                'full_name' => 'عميل', 'phone_normalized' => '+9665002'.self::uniqueDigits(5), 'status' => 'new',
                'assigned_to' => ($owner ?? $this->rep)->id,
            ], $o));
            Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['created_at' => now()->subMinutes($ageMinutes)]);

            return $lead->fresh();
        });
    }

    private function sweepA(): int
    {
        return app(SlaSweeper::class)->escalateMissedDeadlines($this->a['tenant']->fresh('settings'));
    }

    // ------------------------------------------------------------------ the clock

    public function test_working_minutes_skip_the_night(): void
    {
        $this->a['tenant']->settings->forceFill(['timezone' => 'UTC', 'work_days' => [1, 2, 3, 4, 5, 6, 7], 'work_starts_at' => '09:00', 'work_ends_at' => '17:00'])->save();
        $hours = BusinessHours::for($this->a['tenant']->fresh('settings')->settings);

        // Sixteen minutes before closing, thirty minutes of work: fourteen are left for the next morning.
        $from = Carbon::parse('2026-12-21 16:44:00', 'UTC');
        $this->assertSame('2026-12-22 09:14', $hours->addMinutes($from, 30)->setTimezone('UTC')->format('Y-m-d H:i'));
        // Arriving at night: the clock starts when the doors open.
        $this->assertSame('2026-12-22 09:30', $hours->addMinutes(Carbon::parse('2026-12-21 23:00:00', 'UTC'), 30)->setTimezone('UTC')->format('Y-m-d H:i'));
        // Unconfigured is always open: plain minutes.
        $open = BusinessHours::for(null);
        $this->assertSame('2026-12-21 17:14', $open->addMinutes($from, 30)->setTimezone('UTC')->format('Y-m-d H:i'));
    }

    public function test_a_projects_own_target_and_a_priority_lead_move_the_deadline(): void
    {
        $project = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'مشروع سريع', 'automation_settings' => ['sla_minutes' => 10]]));
        $plain = $this->lead($this->a, 5);
        $own = $this->lead($this->a, 9, ['project_id' => $project->id]);
        $settings = $this->a['tenant']->fresh('settings')->settings;

        $a = FirstContactDeadline::for($plain, $settings);
        $b = FirstContactDeadline::for($own->load('project'), $settings);

        $this->assertSame(30, $a['target_minutes']);
        $this->assertSame('workspace', $a['basis']);
        $this->assertSame(10, $b['target_minutes']);
        $this->assertSame('project', $b['basis']);
        $this->assertSame('due_soon', $b['state']);
        $this->assertSame('ok', $a['state']);
    }

    public function test_a_contacted_or_imported_lead_has_no_deadline(): void
    {
        $settings = $this->a['tenant']->fresh('settings')->settings;
        $contacted = $this->lead($this->a, 90);
        Lead::withoutGlobalScopes()->whereKey($contacted->id)->update(['first_contact_at' => now()]);
        $this->assertNull(FirstContactDeadline::for($contacted->fresh(), $settings));
    }

    // ------------------------------------------------------------------ escalation

    public function test_a_missed_deadline_tells_the_managers_once_with_its_category(): void
    {
        Notification::fake();
        $late = $this->lead($this->a, 45);
        $early = $this->lead($this->a, 5);

        $this->assertSame(1, $this->sweepA());
        $this->assertSame(0, $this->sweepA(), 'a second run finds the fence taken');

        Notification::assertSentToTimes($this->manager, SlaBreachNotification::class, 1);
        Notification::assertNotSentTo($this->rep, SlaBreachNotification::class);
        Notification::assertSentTo($this->manager, SlaBreachNotification::class, function (SlaBreachNotification $n) use ($late) {
            $this->assertSame('sla_breach', $n->alertCategory());
            $this->assertSame(SlaBreachNotification::DEADLINE, $n->stage);
            $this->assertSame($late->uuid, $n->toDatabase(null)['lead_id']);

            return true;
        });
        $this->assertNotNull($late->fresh()->sla_escalated_at);
        $this->assertNull($early->fresh()->sla_escalated_at);
    }

    public function test_the_age_rung_and_the_deadline_rung_say_it_once_between_them(): void
    {
        Notification::fake();
        $this->a['tenant']->settings->forceFill(['sla_escalate_after_minutes' => 20])->save();
        $this->lead($this->a, 45);

        $sweeper = app(SlaSweeper::class);
        $tenant = $this->a['tenant']->fresh('settings');
        $sweeper->sweep($tenant);
        $sweeper->escalateMissedDeadlines($tenant);

        Notification::assertSentToTimes($this->manager, SlaBreachNotification::class, 1);
    }

    public function test_the_command_is_safe_to_run_twice(): void
    {
        Notification::fake();
        $this->lead($this->a, 45);

        $this->artisan('leadflow:sweep-sla')->assertSuccessful();
        $this->artisan('leadflow:sweep-sla')->assertSuccessful();

        Notification::assertSentToTimes($this->manager, SlaBreachNotification::class, 1);
    }

    public function test_another_workspace_neither_hears_nor_reads(): void
    {
        Notification::fake();
        $managerB = $this->makeUser($this->b['tenant'], Role::Manager);
        $repB = $this->makeUser($this->b['tenant'], Role::Sales);
        $leadB = $this->lead($this->b, 45, [], $repB);
        $this->lead($this->a, 45);

        $this->sweepA();

        Notification::assertNotSentTo($managerB, SlaBreachNotification::class);
        $this->assertNull($leadB->fresh()->sla_escalated_at, 'A\'s sweep never touches B\'s lead');

        $this->actingAs($this->a['admin'])->putJson('/api/v1/automation/sequence', ['is_enabled' => true, 'message_template' => 'نص خاص بالمساحة أ'])->assertOk();
        $this->actingAs($this->b['admin'])->getJson('/api/v1/automation/sequence')->assertOk()->assertJsonPath('data.sequence.message_template', null);
    }

    // ------------------------------------------------------------------ custom intervals and wording

    public function test_custom_intervals_are_validated_on_the_server(): void
    {
        $admin = $this->actingAs($this->a['admin']);

        $admin->putJson('/api/v1/automation/sequence', ['first_due_minutes' => 45, 'gaps' => [90, 600, 4000]])->assertOk()
            ->assertJsonPath('data.sequence.gaps', [90, 600, 4000])->assertJsonPath('data.sequence.first_due_minutes', 45)
            ->assertJsonPath('data.sequence.limits.gap', [5, 43200]);

        $admin->putJson('/api/v1/automation/sequence', ['gaps' => [2]])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['gaps' => [43201]])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['gaps' => []])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['gaps' => range(10, 90, 10)])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['first_due_minutes' => 0])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['gaps' => [90.5]])->assertStatus(422);
    }

    public function test_the_opt_out_line_must_name_a_word_that_really_stops_messages(): void
    {
        $admin = $this->actingAs($this->a['admin']);

        $admin->putJson('/api/v1/automation/sequence', ['opt_out_footer' => 'شكرًا لوقتك'])->assertStatus(422);
        $admin->putJson('/api/v1/automation/sequence', ['opt_out_footer' => 'لو ما تبي رسائل رد علينا بكلمة إيقاف'])->assertOk()
            ->assertJsonPath('data.sequence.preview.footer', 'لو ما تبي رسائل رد علينا بكلمة إيقاف')->assertJsonPath('data.sequence.preview.sample', true);
        // Clearing it puts the product's own wording back.
        $admin->putJson('/api/v1/automation/sequence', ['opt_out_footer' => ''])->assertOk()
            ->assertJsonPath('data.sequence.preview.footer', SequenceMessage::DEFAULT_FOOTER);

        $this->assertTrue(app(SuppressionList::class)->isStopMessage('إيقاف'), 'the word the footer asks for is one the inbound processor honours');
        $this->assertTrue(SequenceMessage::footerWorks(SequenceMessage::DEFAULT_FOOTER));
    }

    public function test_every_sequence_message_ends_with_the_opt_out_line_and_never_reaches_someone_who_opted_out(): void
    {
        $sequence = $this->asTenant($this->a['tenant'], fn () => ContactSequence::create([
            'name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [180], 'max_attempts' => 3,
            'working_hours_only' => false, 'missed_grace_minutes' => 60, 'max_missed' => 2,
            'message_template' => 'هلا {{name}}، {{unknown}} معك {{agent}}.',
        ]));
        $lead = $this->lead($this->a, 5, ['full_name' => 'نورة السالم']);
        $message = SequenceMessage::for($sequence, $lead, 'المندوب', 'الشركة');

        $this->assertSame('هلا نورة، معك المندوب.', $message['text']);
        $this->assertStringEndsWith(SequenceMessage::DEFAULT_FOOTER, $message['full']);
        $this->assertStringNotContainsString('{{', $message['full']);

        Lead::withoutGlobalScopes()->whereKey($lead->id)->update(['whatsapp_opt_out_at' => now()]);
        $blocked = SequenceMessage::for($sequence, $lead->fresh(), 'المندوب', 'الشركة');
        $this->assertNull($blocked['full']);
        $this->assertSame('opted_out', $blocked['blocked']);
    }

    // ------------------------------------------------------------------ my day

    public function test_my_day_carries_the_leads_own_deadline_and_its_message(): void
    {
        $sequence = $this->asTenant($this->a['tenant'], fn () => ContactSequence::create([
            'name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [180], 'max_attempts' => 3,
            'working_hours_only' => false, 'missed_grace_minutes' => 60, 'max_missed' => 2,
        ]));
        $project = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'مشروع سريع', 'automation_settings' => ['sla_minutes' => 10]]));
        $lead = $this->lead($this->a, 8, ['project_id' => $project->id]);
        $optedOut = $this->lead($this->a, 8, ['project_id' => $project->id]);
        Lead::withoutGlobalScopes()->whereKey($optedOut->id)->update(['whatsapp_opt_out_at' => now()]);
        foreach ([$lead, $optedOut] as $l) {
            $this->asTenant($this->a['tenant'], fn () => ContactSequenceRun::create(['lead_id' => $l->id, 'contact_sequence_id' => $sequence->id, 'sequence_version' => 1, 'status' => ContactSequenceRun::ACTIVE, 'next_due_at' => now()->addMinutes(10)]));
        }

        $items = collect($this->actingAs($this->rep)->getJson('/api/v1/my-day')->assertOk()->json('data.items'))->keyBy('id');

        $this->assertSame('project', $items[$lead->uuid]['sla']['basis']);
        $this->assertSame(10, $items[$lead->uuid]['sla']['target_minutes']);
        $this->assertSame('due_soon', $items[$lead->uuid]['sla']['state']);
        $this->assertStringEndsWith(SequenceMessage::DEFAULT_FOOTER, $items[$lead->uuid]['message']['full']);
        $this->assertNull($items[$optedOut->uuid]['message']);
    }
}
