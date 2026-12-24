<?php

namespace Tests\Feature;

use App\Domain\Qualification\QualificationEngine;
use App\Domain\Sequences\ContactSequenceEngine;
use App\Enums\QualificationStatus;
use App\Enums\Role;
use App\Events\LeadCreated;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Models\ContactSequence;
use App\Models\Lead;
use App\Models\Project;
use App\Models\QualificationProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Qualification per project, the rule version and confidence a verdict carries, and "unreachable" after the whole
 * contact sequence ran. A lead nobody has assessed is "not assessed", never cold, and a person's decision is never
 * touched by any of it.
 *
 * Tenant isolation: workspace B's project profile cannot be read, saved or applied by workspace A
 * (`test_another_workspaces_project_cannot_be_given_a_profile`).
 */
class QualificationProjectAndUnreachableTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private QualificationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadQualified::class, LeadCreated::class, LeadSignal::class]);
        // What a rule does downstream is not under test here; a queued listener has nowhere to run.
        config(['queue.default' => 'null']);
        Notification::fake();
        $this->a = $this->provisionTenant('Qual A');
        $this->b = $this->provisionTenant('Qual B');
        $this->withoutJourney($this->a['tenant']);
        $this->engine = app(QualificationEngine::class);
    }

    private function lead(array $o = []): Lead
    {
        return $this->asTenant($this->a['tenant'], fn () => Lead::create($o + [
            'full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => 'contacted',
        ])->refresh());
    }

    private function profile(array $criteria, ?Project $project = null, bool $enabled = true, int $min = 1, int $version = 1): QualificationProfile
    {
        return $this->asTenant($this->a['tenant'], fn () => QualificationProfile::create([
            'project_id' => $project?->id, 'is_enabled' => $enabled, 'min_matches' => $min, 'version' => $version,
            'criteria' => $this->engine->normalise($criteria),
        ]));
    }

    private function project(string $name): Project
    {
        return $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => $name]));
    }

    public function test_a_project_with_its_own_profile_is_judged_by_it_and_the_rest_by_the_workspace(): void
    {
        $tower = $this->project('برج');
        // Workspace: any budget counts. The tower wants a million.
        $this->profile(['budget' => ['enabled' => true, 'mode' => 'required', 'params' => ['min' => null]], 'reached' => ['enabled' => false], 'replied' => ['enabled' => false], 'form_answers' => ['enabled' => false]], null, true, 0);
        $this->profile(['budget' => ['enabled' => true, 'mode' => 'required', 'params' => ['min' => 1_000_000]], 'reached' => ['enabled' => false], 'replied' => ['enabled' => false], 'form_answers' => ['enabled' => false]], $tower, true, 0, 3);

        $inTower = $this->lead(['project_id' => $tower->id, 'budget_max' => 400_000]);
        $elsewhere = $this->lead(['budget_max' => 400_000]);

        $this->asTenant($this->a['tenant'], function () use ($inTower, $elsewhere) {
            $this->engine->apply($inTower);
            $this->engine->apply($elsewhere);
        });

        $this->assertSame(QualificationStatus::NotQualified, $inTower->fresh()->qualification_status);
        $this->assertSame(3, $inTower->fresh()->qualification_rule_version);
        $this->assertSame(QualificationStatus::Qualified, $elsewhere->fresh()->qualification_status);
        $this->assertSame(1, $elsewhere->fresh()->qualification_rule_version);
    }

    public function test_a_verdict_carries_its_confidence_and_a_person_override_clears_it_but_stays(): void
    {
        $this->profile(['reached' => ['enabled' => true, 'mode' => 'optional'], 'budget' => ['enabled' => true, 'mode' => 'optional'], 'replied' => ['enabled' => false], 'form_answers' => ['enabled' => false]], null, true, 1);
        $lead = $this->lead(['first_contact_at' => now()->subHour()]);

        $this->asTenant($this->a['tenant'], fn () => $this->engine->apply($lead));
        $fresh = $lead->fresh();
        $this->assertSame(QualificationStatus::Qualified, $fresh->qualification_status);
        // reached known, budget unknown: one of two criteria was known.
        $this->assertSame(50, $fresh->qualification_confidence);

        $manager = $this->makeUser($this->a['tenant'], Role::Manager);
        $this->asTenant($this->a['tenant'], fn () => $this->engine->decide($lead->fresh(), QualificationStatus::NotQualified, $manager, 'not_a_buyer'));
        $this->asTenant($this->a['tenant'], fn () => $this->engine->apply($lead->fresh()));

        $after = $lead->fresh();
        $this->assertSame(QualificationStatus::NotQualified, $after->qualification_status);
        $this->assertSame('manual', $after->qualification_source);
        $this->assertSame($manager->id, $after->qualification_decided_by);
        $this->assertNull($after->qualification_confidence);
    }

    public function test_nothing_assessed_is_never_cold_and_never_becomes_unreachable_without_rules_on(): void
    {
        $lead = $this->lead();
        $this->assertSame(QualificationStatus::Unqualified, $lead->qualification_status);

        $this->assertFalse($this->asTenant($this->a['tenant'], fn () => $this->engine->markUnreachable($lead, 5)));
        $this->assertSame(QualificationStatus::Unqualified, $lead->fresh()->qualification_status);
    }

    public function test_an_exhausted_sequence_marks_the_lead_unreachable_and_a_reply_lifts_it(): void
    {
        $this->profile(['reached' => ['enabled' => true, 'mode' => 'optional'], 'replied' => ['enabled' => false], 'budget' => ['enabled' => false], 'form_answers' => ['enabled' => false]], null, true, 1, 2);
        $this->asTenant($this->a['tenant'], fn () => ContactSequence::create([
            'name' => 'تسلسل', 'is_enabled' => true, 'first_due_minutes' => 15, 'gaps' => [60], 'max_attempts' => 2, 'working_hours_only' => false,
        ]));
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $lead = $this->lead(['assigned_to' => $rep->id]);
        $sequence = app(ContactSequenceEngine::class);

        $this->asTenant($this->a['tenant'], function () use ($lead, $sequence) {
            $sequence->start($lead);
            foreach ([1, 2] as $n) {
                $lead->forceFill(['last_contact_at' => now()->addSeconds($n)])->saveQuietly();
                $sequence->outcome($lead->fresh(), 'no_answer');
            }
        });

        $marked = $lead->fresh();
        $this->assertSame(QualificationStatus::Unreachable, $marked->qualification_status);
        $this->assertSame('no_answer', $marked->qualification_reason);
        $this->assertSame(2, $marked->qualification_explain['attempts']);
        $this->assertSame(2, $marked->qualification_rule_version);

        // The customer writes back and has now been reached: the rules judge again.
        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $lead->forceFill(['first_contact_at' => now()])->saveQuietly();
            app(ContactSequenceEngine::class)->onEvent(new LeadReplied($lead->fresh()));
        });
        $this->assertNotSame(QualificationStatus::Unreachable, $lead->fresh()->qualification_status);
    }

    public function test_unreachable_never_overrides_a_person_or_a_qualified_lead(): void
    {
        $this->profile(['reached' => ['enabled' => true, 'mode' => 'optional'], 'replied' => ['enabled' => false], 'budget' => ['enabled' => false], 'form_answers' => ['enabled' => false]], null, true, 1);
        $manager = $this->makeUser($this->a['tenant'], Role::Manager);

        $decided = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $this->engine->decide($decided, QualificationStatus::Qualified, $manager));
        $this->assertFalse($this->asTenant($this->a['tenant'], fn () => $this->engine->markUnreachable($decided->fresh(), 5)));

        $ruled = $this->lead(['first_contact_at' => now()->subHour()]);
        $this->asTenant($this->a['tenant'], fn () => $this->engine->apply($ruled));
        $this->assertSame(QualificationStatus::Qualified, $ruled->fresh()->qualification_status);
        $this->assertFalse($this->asTenant($this->a['tenant'], fn () => $this->engine->markUnreachable($ruled->fresh(), 5)));
    }

    public function test_the_api_saves_a_project_profile_with_a_version_and_inherits_otherwise(): void
    {
        $tower = $this->project('برج');
        $admin = $this->actingAs($this->a['admin']);

        $admin->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true, 'min_matches' => 1])->assertOk()->assertJsonPath('data.version', 1);

        $admin->getJson('/api/v1/settings/qualification-rules?project='.$tower->uuid)->assertOk()
            ->assertJsonPath('data.inherits_workspace', true)->assertJsonPath('data.project_id', $tower->uuid);

        $admin->patchJson('/api/v1/settings/qualification-rules', ['project' => $tower->uuid, 'criteria' => ['budget' => ['enabled' => true, 'mode' => 'required', 'params' => ['min' => 900000]]]])
            ->assertOk()->assertJsonPath('data.inherits_workspace', false)->assertJsonPath('data.version', 1);
        // Same behaviour again: the version does not move. A different one: it does.
        $admin->patchJson('/api/v1/settings/qualification-rules', ['project' => $tower->uuid, 'criteria' => ['budget' => ['params' => ['min' => 900000]]]])->assertOk()->assertJsonPath('data.version', 1);
        $admin->patchJson('/api/v1/settings/qualification-rules', ['project' => $tower->uuid, 'criteria' => ['budget' => ['params' => ['min' => 1200000]]]])->assertOk()->assertJsonPath('data.version', 2);

        // The workspace default is untouched by all of that.
        $admin->getJson('/api/v1/settings/qualification-rules')->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.criteria.budget.mode', 'optional');
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => QualificationProfile::query()->count()));
    }

    public function test_the_board_counts_unreachable_and_the_list_it_opens_agrees(): void
    {
        $lead = $this->lead();
        $this->asTenant($this->a['tenant'], fn () => $lead->forceFill(['qualification_status' => QualificationStatus::Unreachable, 'qualification_source' => 'rule'])->saveQuietly());
        $this->lead();

        $board = $this->actingAs($this->a['admin'])->getJson('/api/v1/qualification/board')->assertOk();
        $this->assertSame(1, $board->json('data.counts.unreachable'));
        $this->assertSame(1, $board->json('data.counts.unassessed'));

        $list = $this->actingAs($this->a['admin'])->getJson('/api/v1/leads?view=unreachable')->assertOk();
        $this->assertSame(1, $list->json('meta.total') ?? count($list->json('data')));
    }

    public function test_another_workspaces_project_cannot_be_given_a_profile(): void
    {
        $theirs = $this->asTenant($this->b['tenant'], fn () => Project::create(['name' => 'برج ب']));

        $this->actingAs($this->a['admin'])->patchJson('/api/v1/settings/qualification-rules', ['project' => $theirs->uuid, 'is_enabled' => true])->assertNotFound();
        $this->actingAs($this->a['admin'])->getJson('/api/v1/settings/qualification-rules?project='.$theirs->uuid)->assertNotFound();

        // Their own profile never judges our lead, and ours never judges theirs.
        $this->asTenant($this->b['tenant'], fn () => QualificationProfile::create(['project_id' => $theirs->id, 'is_enabled' => true, 'min_matches' => 0, 'version' => 9, 'criteria' => $this->engine->normalise([])]));
        $this->assertSame(0, $this->asTenant($this->a['tenant'], fn () => QualificationProfile::query()->count()));
        $this->assertFalse($this->asTenant($this->a['tenant'], fn () => $this->engine->profileFor(null, $theirs->id))->is_enabled);
    }
}
