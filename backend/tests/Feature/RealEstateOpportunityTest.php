<?php

namespace Tests\Feature;

use App\Domain\RealEstate\RealEstatePriority;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The opportunity page's facts: declared priority only, honest availability, three separate values. */
class RealEstateOpportunityTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Opp Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس', 'sales_template' => 'real_estate']));
    }

    private function unit(string $code, array $extra = []): Property
    {
        return $this->asTenant($this->t['tenant'], fn () => Property::create($extra + ['project_id' => $this->project->id, 'code' => $code, 'property_type' => 'apartment', 'price_minor' => 80_000_000]));
    }

    private function lead(array $extra = []): Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::create($extra + [
            'full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'project_id' => $this->project->id,
            'status' => 'contacted', 'assigned_to' => $this->t['admin']->id,
        ]));
    }

    private function opportunity(Lead $lead): array
    {
        return $this->actingAs($this->t['admin'])->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->assertOk()->json('data.opportunity');
    }

    public function test_priority_comes_only_from_declared_facts_and_nothing_declared_is_unrated_not_low(): void
    {
        $this->assertNull($this->opportunity($this->lead())['priority']['level']);

        $hot = $this->opportunity($this->lead(['purchase_timeline' => 'within_month', 'financing_status' => 'approved', 'appointment_interest' => true]));
        $this->assertSame('high', $hot['priority']['level']);
        $this->assertSame(['timeline_within_month', 'financing_ready', 'asked_for_visit'], array_column($hot['priority']['reasons'], 'key'));
        $this->assertSame('declared_rules_v1', $hot['priority']['basis']);
    }

    public function test_who_the_person_is_never_changes_the_priority(): void
    {
        $declared = ['purchase_timeline' => 'within_3_months', 'payment_method' => 'cash'];
        $a = $this->opportunity($this->lead($declared + ['full_name' => 'أحمد', 'nationality' => 'سعودي', 'city' => 'الرياض']));
        $b = $this->opportunity($this->lead($declared + ['full_name' => 'John', 'nationality' => 'Other', 'city' => 'Elsewhere']));

        $this->assertSame($a['priority'], $b['priority']);

        // And the rule file itself cannot read those fields.
        $source = file_get_contents((new \ReflectionClass(RealEstatePriority::class))->getFileName());
        foreach (['nationality', 'full_name', 'language', 'city', 'gender'] as $trait) {
            $this->assertStringNotContainsString($trait, $source);
        }
    }

    public function test_candidates_never_include_a_reserved_sold_hidden_or_unpriced_unit(): void
    {
        $free = $this->unit('F-1');
        $this->unit('R-1', ['status' => 'reserved']);
        $this->unit('S-1', ['status' => 'sold']);
        $this->unit('H-1', ['status' => 'hidden']);
        $this->unit('N-1', ['price_minor' => null]);
        $this->unit('X-1', ['price_minor' => 500_000_000]);

        $opportunity = $this->opportunity($this->lead(['preferred_property_type' => 'شقة', 'budget_max' => 900_000, 'transaction_type' => 'buy']));

        $this->assertSame([$free->uuid], array_column($opportunity['candidates'], 'id'));
        $this->assertFalse($opportunity['candidates'][0]['availability']['verified']);
    }

    public function test_a_unit_held_by_someone_else_is_shown_as_it_is_and_cannot_be_offered(): void
    {
        $unit = $this->unit('A-1');
        $holder = $this->lead();
        $asker = $this->lead(['interested_property_id' => $unit->id]);
        $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $holder->uuid, 'property_id' => $unit->uuid])->assertCreated();

        $theirs = $this->opportunity($asker);

        $this->assertSame('reserved', $theirs['unit']['status']);
        $this->assertFalse($theirs['unit']['can_offer']);

        // For the customer who holds it, it is theirs to offer.
        $this->asTenant($this->t['tenant'], fn () => $holder->forceFill(['interested_property_id' => $unit->id])->save());
        $this->assertTrue($this->opportunity($holder)['unit']['can_offer']);
    }

    public function test_the_three_values_stay_separate_and_nothing_is_derived_from_a_unit_price(): void
    {
        $unit = $this->unit('V-1');
        $lead = $this->lead(['interested_property_id' => $unit->id]);
        $value = $this->opportunity($lead)['value'];
        $this->assertSame([null, null, null], array_values($value));

        $this->asTenant($this->t['tenant'], fn () => $lead->forceFill(['expected_value_minor' => 70_000_000])->save());
        $this->actingAs($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $lead->uuid, 'property_id' => $unit->uuid, 'amount' => 5000])->assertCreated();

        $value = $this->opportunity($lead)['value'];
        $this->assertSame(700000, (int) $value['expected']);
        $this->assertSame(5000, (int) $value['reserved']);
        $this->assertNull($value['realised']);
    }

    public function test_a_booked_visit_is_not_a_visit_that_happened(): void
    {
        $lead = $this->lead();
        $id = $this->actingAs($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data.appointment.id');

        $o = $this->opportunity($lead);
        $this->assertFalse($o['visits'][0]['happened']);
        $milestones = array_column($o['milestones'], null, 'key');
        $this->assertNotNull($milestones['visit_booked']['at']);
        $this->assertNull($milestones['visit_done']['at']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/appointments/{$id}/transition", ['to' => 'no_show'])->assertOk();
        $milestones = array_column($this->opportunity($lead)['milestones'], null, 'key');
        $this->assertSame('no_show', $milestones['visit_done']['result']);
    }

    public function test_a_stage_the_project_switched_off_is_stepped_over(): void
    {
        $this->actingAs($this->t['admin'])->putJson("/api/v1/projects/{$this->project->uuid}/sales-template", ['template' => 'real_estate', 'config' => ['stages' => ['contacted', 'qualified', 'appointment']]])->assertOk();

        $lead = $this->lead(['status' => 'contacted']);
        $this->assertSame('qualified', $this->opportunity($lead)['next_stage']);

        $milestones = array_column($this->opportunity($lead)['milestones'], null, 'key');
        $this->assertFalse($milestones['contacted']['applies']);
        $this->assertTrue($milestones['inbound']['applies']);
    }

    public function test_only_someone_who_may_edit_the_project_switches_the_template_and_it_is_audited(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $this->actingAs($rep)->putJson("/api/v1/projects/{$this->project->uuid}/sales-template", ['template' => null])->assertForbidden();

        $this->actingAs($this->t['admin'])->putJson("/api/v1/projects/{$this->project->uuid}/sales-template", ['template' => null])->assertOk()->assertJsonPath('data.template.active', false);
        $this->assertSame(1, \DB::table('audit_logs')->where('action', 'project.sales_template_changed')->count());
    }

    public function test_another_workspace_cannot_open_the_opportunity_or_the_template(): void
    {
        $lead = $this->lead();
        $b = $this->provisionTenant('Other Co');

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->assertNotFound();
        $this->actingAs($b['admin'])->getJson("/api/v1/projects/{$this->project->uuid}/sales-template")->assertNotFound();
        $this->actingAs($b['admin'])->putJson("/api/v1/projects/{$this->project->uuid}/sales-template", ['template' => null])->assertNotFound();
    }

    public function test_a_rep_cannot_open_the_opportunity_of_a_lead_that_is_not_theirs(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $lead = $this->lead();

        $this->actingAs($rep)->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->assertStatus(403);
    }
}
