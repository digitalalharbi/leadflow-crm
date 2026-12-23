<?php

namespace Tests\Feature;

use App\Domain\Qualification\QualificationEngine;
use App\Enums\LeadStatus;
use App\Enums\QualificationStatus;
use App\Enums\Role;
use App\Events\LeadCreated;
use App\Events\LeadQualified;
use App\Models\Lead;
use App\Models\QualificationProfile;
use App\Services\Leads\LeadScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Qualification without the AI agent: a workspace's own rules, a person's one-tap decision, and the board.
 * Every test that crosses a workspace says so: one tenant never judges, lists or counts another's lead.
 */
class QualificationRulesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        // The hand-off listeners are not what is under test here.
        Event::fake([LeadQualified::class, LeadCreated::class]);
        $this->a = $this->provisionTenant('Alpha Q');
        $this->b = $this->provisionTenant('Beta Q');
    }

    private function lead(array $t, array $attributes = []): Lead
    {
        static $n = 0;
        $n++;

        return $this->asTenant($t['tenant'], fn () => Lead::create($attributes + [
            'full_name' => 'عميل '.$n,
            'phone' => '05'.self::uniqueDigits(8),
            'phone_normalized' => '+9665'.self::uniqueDigits(8),
        ])->refresh());
    }

    /** @param array<string,mixed> $criteria */
    private function rules(array $t, array $criteria = [], bool $enabled = true, int $min = 1): void
    {
        $this->asTenant($t['tenant'], function () use ($criteria, $enabled, $min) {
            $engine = app(QualificationEngine::class);
            QualificationProfile::query()->updateOrCreate([], [
                'is_enabled' => $enabled,
                'min_matches' => $min,
                'criteria' => $engine->normalise($criteria),
            ]);
        });
    }

    private function only(array $keys, array $extra = []): array
    {
        $all = array_map(fn () => ['enabled' => false], QualificationEngine::CRITERIA);

        foreach ($keys as $key => $config) {
            $all[$key] = ['enabled' => true] + $config;
        }

        return $all + $extra;
    }

    private function verdict(array $t, Lead $lead): array
    {
        return $this->asTenant($t['tenant'], fn () => app(QualificationEngine::class)->evaluate($lead->fresh()));
    }

    public function test_a_lead_with_nothing_known_needs_review_and_is_never_guessed(): void
    {
        $this->rules($this->a, $this->only(['budget' => ['mode' => 'required'], 'reached' => []]));
        $lead = $this->lead($this->a);

        $v = $this->verdict($this->a, $lead);

        $this->assertSame(QualificationStatus::NeedsReview, $v['status']);
        $this->assertSame(['unknown', 'unknown'], array_column($v['criteria'], 'state'));
    }

    public function test_required_criteria_and_the_optional_minimum_give_qualified(): void
    {
        $this->rules($this->a, $this->only(['budget' => ['mode' => 'required', 'params' => ['min' => 500000]], 'reached' => [], 'replied' => []]), true, 2);
        $lead = $this->lead($this->a, ['budget_max' => 800000, 'first_contact_at' => now()->subHour(), 'first_response_at' => now()]);

        $v = $this->verdict($this->a, $lead);

        $this->assertSame(QualificationStatus::Qualified, $v['status']);
        $this->assertSame(3, $v['matched']);
    }

    public function test_a_required_criterion_that_plainly_fails_gives_not_qualified_with_its_reason(): void
    {
        $this->rules($this->a, $this->only(['budget' => ['mode' => 'required', 'params' => ['min' => 500000]]]));
        $lead = $this->lead($this->a, ['budget_max' => 100000]);

        $v = $this->verdict($this->a, $lead);

        $this->assertSame(QualificationStatus::NotQualified, $v['status']);
        $this->assertSame('rule_budget', $v['reason']);
    }

    public function test_city_and_source_lists_judge_only_what_is_known(): void
    {
        $this->rules($this->a, $this->only(['city' => ['mode' => 'required', 'params' => ['values' => ['الرياض', 'جدة']]]]));

        $this->assertSame(QualificationStatus::Qualified, $this->verdict($this->a, $this->lead($this->a, ['city' => 'الرياض']))['status']);
        $this->assertSame(QualificationStatus::NotQualified, $this->verdict($this->a, $this->lead($this->a, ['city' => 'أبها']))['status']);
        $this->assertSame(QualificationStatus::NeedsReview, $this->verdict($this->a, $this->lead($this->a))['status']);
    }

    public function test_replying_within_the_window_is_judged_from_the_real_times(): void
    {
        $this->rules($this->a, $this->only(['responded_within' => ['mode' => 'required', 'params' => ['minutes' => 30]]]));
        $fast = $this->lead($this->a, ['first_contact_at' => now()->subHours(3), 'first_response_at' => now()->subHours(3)->addMinutes(10)]);
        $slow = $this->lead($this->a, ['first_contact_at' => now()->subHours(5), 'first_response_at' => now()->subHours(2)]);
        $silent = $this->lead($this->a, ['first_contact_at' => now()->subMinutes(5)]);

        $this->assertSame(QualificationStatus::Qualified, $this->verdict($this->a, $fast)['status']);
        $this->assertSame(QualificationStatus::NotQualified, $this->verdict($this->a, $slow)['status']);
        $this->assertSame(QualificationStatus::NeedsReview, $this->verdict($this->a, $silent)['status']);
    }

    public function test_rules_run_on_a_new_lead_and_follow_it_when_the_facts_arrive(): void
    {
        $this->rules($this->a, $this->only(['reached' => [], 'budget' => []]), true, 2);

        // Made the way a rep makes one: the same scoring pass every new lead goes through.
        $uuid = $this->actingAs($this->a['admin'])->postJson('/api/v1/leads', ['full_name' => 'عميل جديد', 'phone' => '05'.self::uniqueDigits(8)])->assertCreated()->json('data.lead.id');
        $lead = $this->asTenant($this->a['tenant'], fn () => Lead::where('uuid', $uuid)->firstOrFail());
        $this->assertSame(QualificationStatus::NeedsReview, $lead->qualification_status);
        $this->assertSame('rule', $lead->qualification_source);
        $this->assertCount(2, $lead->qualification_explain['criteria']);

        $this->asTenant($this->a['tenant'], fn () => $lead->update(['first_contact_at' => now(), 'budget_max' => 900000]));

        $this->assertSame(QualificationStatus::Qualified, $lead->fresh()->qualification_status);
        $this->assertNotNull($lead->fresh()->qualified_at);
    }

    public function test_rules_that_are_off_change_nothing(): void
    {
        $this->rules($this->a, $this->only(['reached' => []]), false);
        $lead = $this->lead($this->a, ['first_contact_at' => now()]);

        $this->assertNull($lead->qualification_source);
        $this->assertSame(QualificationStatus::Unqualified, $lead->qualification_status);
    }

    public function test_a_persons_decision_is_never_overwritten_by_a_rule_or_by_answers(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $lead = $this->lead($this->a, ['assigned_to' => $rep->id]);
        $this->rules($this->a, $this->only(['reached' => []]), true, 1);

        $this->actingAs($rep)->postJson("/api/v1/leads/{$lead->uuid}/qualification/decision", ['decision' => 'not_qualified', 'reason' => 'not_interested'])->assertOk();

        $this->asTenant($this->a['tenant'], fn () => $lead->fresh()->update(['first_contact_at' => now()]));
        $this->assertSame(QualificationStatus::NotQualified, $lead->fresh()->qualification_status);

        $this->asTenant($this->a['tenant'], function () use ($lead) {
            $fresh = $lead->fresh();
            $this->assertSame(QualificationStatus::NotQualified, app(LeadScoringService::class)->qualificationStatus($fresh));
        });
    }

    public function test_not_qualified_needs_a_reason_and_leaves_the_stage_alone(): void
    {
        $admin = $this->a['admin'];
        $lead = $this->lead($this->a, ['status' => LeadStatus::Contacted]);

        $this->actingAs($admin)->postJson("/api/v1/leads/{$lead->uuid}/qualification/decision", ['decision' => 'not_qualified'])->assertStatus(422);
        $this->actingAs($admin)->postJson("/api/v1/leads/{$lead->uuid}/qualification/decision", ['decision' => 'not_qualified', 'reason' => 'invented'])->assertStatus(422);
        $this->assertSame(QualificationStatus::Unqualified, $lead->fresh()->qualification_status);

        $this->actingAs($admin)->postJson("/api/v1/leads/{$lead->uuid}/qualification/decision", ['decision' => 'not_qualified', 'reason' => 'budget_mismatch', 'note' => 'ميزانيته أقل'])
            ->assertOk()->assertJsonPath('data.lead.qualification_status', 'not_qualified');

        $fresh = $lead->fresh();
        $this->assertSame(LeadStatus::Contacted, $fresh->status);
        $this->assertSame('manual', $fresh->qualification_source);
        $this->assertSame('budget_mismatch', $fresh->qualification_reason);
        $this->assertDatabaseHas('lead_activities', ['lead_id' => $lead->id, 'type' => 'qualification_updated']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->a['tenant']->id, 'action' => 'lead.qualification_decided']);
    }

    public function test_qualified_by_a_person_stamps_the_time_and_clears_a_reason(): void
    {
        $lead = $this->lead($this->a);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$lead->uuid}/qualification/decision", ['decision' => 'qualified', 'reason' => 'other'])->assertOk();

        $fresh = $lead->fresh();
        $this->assertSame(QualificationStatus::Qualified, $fresh->qualification_status);
        $this->assertNotNull($fresh->qualified_at);
        $this->assertNull($fresh->qualification_reason);
    }

    public function test_backfill_is_a_dry_run_first_idempotent_and_scoped_to_its_workspace(): void
    {
        $this->rules($this->a, $this->only(['budget' => []]), false, 1);
        $this->rules($this->b, $this->only(['budget' => []]), true, 1);
        $mine = $this->lead($this->a, ['budget_max' => 700000]);
        $theirs = $this->lead($this->b, ['budget_max' => 700000]);
        // Unjudged on purpose: written before rules were on.
        $this->asTenant($this->b['tenant'], fn () => $theirs->forceFill(['qualification_source' => null, 'qualification_status' => 'unqualified'])->saveQuietly());

        $admin = $this->a['admin'];
        $dry = $this->actingAs($admin)->postJson('/api/v1/settings/qualification-rules/run', [])->assertOk()->json('data');
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(1, $dry['scanned']);
        $this->assertSame(1, $dry['changed']);
        $this->assertSame(QualificationStatus::Unqualified, $mine->fresh()->qualification_status);

        $this->actingAs($admin)->postJson('/api/v1/settings/qualification-rules/run', ['dry_run' => false])->assertOk()->assertJsonPath('data.changed', 1);
        $this->assertSame(QualificationStatus::Qualified, $mine->fresh()->qualification_status);

        $again = $this->actingAs($admin)->postJson('/api/v1/settings/qualification-rules/run', ['dry_run' => false])->json('data');
        $this->assertSame(0, $again['changed']);

        // Tenant isolation: A's pass never touched B's lead, and B's lead keeps its own state.
        $this->assertSame(QualificationStatus::Unqualified, $theirs->fresh()->qualification_status);
    }

    public function test_the_artisan_command_is_a_dry_run_unless_told_to_apply(): void
    {
        $this->rules($this->a, $this->only(['budget' => []]), true, 1);
        $lead = $this->lead($this->a, ['budget_max' => 700000]);
        $this->asTenant($this->a['tenant'], fn () => $lead->forceFill(['qualification_source' => null, 'qualification_status' => 'unqualified'])->saveQuietly());

        $this->artisan('leadflow:qualify', ['--tenant' => $this->a['tenant']->slug])->assertSuccessful();
        $this->assertSame(QualificationStatus::Unqualified, $lead->fresh()->qualification_status);

        $this->artisan('leadflow:qualify', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();
        $this->assertSame(QualificationStatus::Qualified, $lead->fresh()->qualification_status);
    }

    public function test_only_an_admin_changes_the_rules_and_the_change_is_audited(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);

        $this->actingAs($rep)->patchJson('/api/v1/settings/qualification-rules', ['is_enabled' => true])->assertForbidden();

        $this->actingAs($this->a['admin'])->patchJson('/api/v1/settings/qualification-rules', [
            'is_enabled' => true,
            'min_matches' => 3,
            'criteria' => ['city' => ['enabled' => true, 'mode' => 'required', 'params' => ['values' => ['الرياض']]], 'nonsense' => ['enabled' => true]],
        ])->assertOk()->assertJsonPath('data.criteria.city.params.values.0', 'الرياض')->assertJsonMissingPath('data.criteria.nonsense');

        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->a['tenant']->id, 'action' => 'qualification.rules_changed']);
        // Another workspace still has its own, untouched, default.
        $this->actingAs($this->b['admin'])->getJson('/api/v1/settings/qualification-rules')->assertOk()->assertJsonPath('data.is_enabled', false);
    }

    public function test_bulk_decisions_reach_only_the_leads_the_person_may_work(): void
    {
        $rep = $this->makeUser($this->a['tenant'], Role::Sales);
        $mine = $this->lead($this->a, ['assigned_to' => $rep->id]);
        $colleagues = $this->lead($this->a);
        $foreign = $this->lead($this->b);

        $this->actingAs($rep)->postJson('/api/v1/qualification/bulk', [
            'decision' => 'not_qualified', 'reason' => 'not_a_buyer', 'uuids' => [$mine->uuid, $colleagues->uuid, $foreign->uuid],
        ])->assertOk()->assertJsonPath('data.updated', 1)->assertJsonPath('data.skipped', 2);

        $this->assertSame(QualificationStatus::NotQualified, $mine->fresh()->qualification_status);
        $this->assertSame(QualificationStatus::Unqualified, $colleagues->fresh()->qualification_status);
        $this->assertSame(QualificationStatus::Unqualified, $foreign->fresh()->qualification_status);

        $this->actingAs($rep)->postJson('/api/v1/qualification/bulk', ['decision' => 'not_qualified', 'uuids' => [$mine->uuid]])->assertStatus(422);
    }

    public function test_another_workspaces_lead_is_not_found_by_its_uuid(): void
    {
        $foreign = $this->lead($this->b);

        $this->actingAs($this->a['admin'])->postJson("/api/v1/leads/{$foreign->uuid}/qualification/decision", ['decision' => 'qualified'])->assertNotFound();
        $this->assertSame(QualificationStatus::Unqualified, $foreign->fresh()->qualification_status);
    }

    public function test_the_board_counts_are_the_same_rules_the_list_filter_uses_and_never_cross_workspaces(): void
    {
        $this->lead($this->a);
        $q = $this->lead($this->a);
        $n1 = $this->lead($this->a);
        $n2 = $this->lead($this->a);
        $this->lead($this->b);
        $other = $this->lead($this->b);
        $admin = $this->a['admin'];

        $this->actingAs($admin)->postJson("/api/v1/leads/{$q->uuid}/qualification/decision", ['decision' => 'qualified'])->assertOk();
        $this->actingAs($admin)->postJson('/api/v1/qualification/bulk', ['decision' => 'not_qualified', 'reason' => 'wrong_number', 'uuids' => [$n1->uuid, $n2->uuid]])->assertOk();
        $this->actingAs($this->b['admin'])->postJson("/api/v1/leads/{$other->uuid}/qualification/decision", ['decision' => 'qualified'])->assertOk();

        $board = $this->actingAs($admin)->getJson('/api/v1/qualification/board')->assertOk()->json('data');

        $this->assertSame(1, $board['counts']['qualified']);
        $this->assertSame(2, $board['counts']['not_qualified']);
        $this->assertSame(1, $board['counts']['unassessed']);
        $this->assertSame(4, $board['counts']['open']);
        $this->assertSame([['reason' => 'wrong_number', 'count' => 2]], $board['reasons']);
        $this->assertSame(3, $board['by_source']['manual']);

        foreach (['qualified', 'not_qualified', 'needs_review', 'unassessed'] as $key) {
            $list = $this->actingAs($admin)->getJson('/api/v1/leads?view='.$key)->assertOk()->json('meta.total');
            $this->assertSame($board['counts'][$key], $list, $key);
        }
    }
}
