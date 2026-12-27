<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormTemplates;
use App\Models\AutomationActionLog;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What happened to the people a form brought, after they registered: owner, notice, first reach. One honest state each, a
 * recommendation that waits for a person stays "approval", and every number opens the list of exactly those people.
 *
 * Tenant isolation: test_another_workspace_reads_nothing_of_it.
 */
class FormAftercareTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Aftercare Co');
        $this->rival = $this->provisionTenant('Rival Aftercare Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $this->formId = $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'تسجيل', 'project_id' => $project->uuid] + FormTemplates::get('investment_qualification'))->assertCreated()->json('data.form.id');
    }

    /** @param  array<string,mixed>  $extra */
    private function lead(string $n, array $extra = [], array $logs = []): Lead
    {
        return $this->asTenant($this->t['tenant'], function () use ($n, $extra, $logs) {
            $form = LandingForm::where('uuid', $this->formId)->first();
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => '+9665513'.str_pad($n, 5, '0', STR_PAD_LEFT), 'phone_normalized' => '+9665513'.str_pad($n, 5, '0', STR_PAD_LEFT), 'status' => 'new']);
            $lead->forceFill(['landing_form_id' => $form->id] + $extra)->save();

            foreach ($logs as [$type, $result]) {
                AutomationActionLog::create(['lead_id' => $lead->id, 'action_type' => $type, 'result' => $result, 'mode' => 'auto', 'trigger' => 'lead_created', 'happened_at' => now(), 'action' => ['type' => $type]]);
            }

            return $lead;
        });
    }

    private function aftercare(?array $as = null): array
    {
        return $this->actingAs($as['admin'] ?? $this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/aftercare")->assertOk()->json('data');
    }

    public function test_each_step_is_counted_in_its_own_honest_state(): void
    {
        $owner = $this->asTenant($this->t['tenant'], fn () => User::where('tenant_id', $this->t['tenant']->id)->first());
        $this->lead('1', ['assigned_to' => $owner->id, 'first_contact_at' => now()], [['notify', 'completed']]);
        $this->lead('2', [], [['notify', 'failed'], ['send_whatsapp', 'needs_human']]);
        $this->lead('3', [], [['send_whatsapp', 'waiting']]);
        $this->lead('4');

        $d = $this->aftercare();

        $this->assertSame(4, $d['total']);
        $this->assertSame(['assign' => 1, 'notify' => 1, 'reach' => 1], ['assign' => $d['steps']['assign']['done'], 'notify' => $d['steps']['notify']['done'], 'reach' => $d['steps']['reach']['done']]);
        $this->assertSame(1, $d['steps']['notify']['failed']);
        $this->assertSame(1, $d['steps']['reach']['approval']);
        $this->assertSame(1, $d['steps']['reach']['waiting']);
        $this->assertSame(3, $d['steps']['assign']['none']);
        $this->assertSame(4, array_sum(array_intersect_key($d['steps']['reach'], array_flip(['done', 'approval', 'failed', 'waiting', 'none']))));
    }

    public function test_a_step_made_up_for_counts_as_done_not_failed(): void
    {
        $this->lead('1', [], [['notify', 'failed'], ['notify', 'recovered']]);

        $this->assertSame(1, $this->aftercare()['steps']['notify']['done']);
        $this->assertSame(0, $this->aftercare()['steps']['notify']['failed']);
    }

    public function test_a_form_with_nobody_says_absent_not_zero(): void
    {
        $d = $this->aftercare();

        $this->assertSame(0, $d['total']);
        $this->assertNull($d['steps']['reach']['done']);
    }

    public function test_manual_imported_and_merged_leads_are_not_counted(): void
    {
        $this->lead('1');
        $this->lead('2', ['provider' => 'manual']);
        $this->lead('3', ['merged_into_id' => $this->lead('4')->id]);

        $this->assertSame(2, $this->aftercare()['total']);
    }

    public function test_every_number_opens_a_list_of_its_own_length(): void
    {
        $this->lead('1', [], [['notify', 'failed']]);
        $this->lead('2', [], [['notify', 'failed']]);
        $this->lead('3', [], [['notify', 'waiting']]);

        $d = $this->aftercare();

        foreach (['assign', 'notify', 'reach'] as $step) {
            foreach (['done', 'approval', 'failed', 'waiting', 'none'] as $bucket) {
                $list = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads?landing_form={$this->formId}&aftercare={$step}.{$bucket}")->assertOk();
                $this->assertSame((int) $d['steps'][$step][$bucket], (int) $list->json('meta.total'), "{$step}.{$bucket}");
            }
        }
    }

    public function test_another_workspace_reads_nothing_of_it(): void
    {
        $this->lead('1', [], [['notify', 'completed']]);

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/aftercare")->assertNotFound();
        $this->assertSame(0, (int) $this->actingAs($this->rival['admin'])->getJson("/api/v1/leads?landing_form={$this->formId}&aftercare=notify.done")->assertOk()->json('meta.total'));
    }
}
