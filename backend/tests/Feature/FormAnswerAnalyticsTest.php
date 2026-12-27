<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormAnswerAnalytics;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a form's answers say, for a business that is not property: the field is "الباقة" (a package), nothing about it is
 * known to the code. Spellings fold into one answer and the originals are kept; free words are counted, never listed.
 *
 * Tenant isolation: test_another_workspace_reads_nothing_of_it.
 */
class FormAnswerAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Answers Co');
        $this->rival = $this->provisionTenant('Rival Answers Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $d = FormTemplates::get('investment_qualification');
        $this->formId = $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'باقات', 'project_id' => $project->uuid] + $d)->assertCreated()->json('data.form.id');
    }

    private function lead(string $n, ?string $package, bool $qualified, bool $won, ?string $note = null, ?int $mergedInto = null): void
    {
        $this->asTenant($this->t['tenant'], function () use ($n, $package, $qualified, $won, $note, $mergedInto) {
            $form = LandingForm::where('uuid', $this->formId)->first();
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => '+9665512'.str_pad($n, 5, '0', STR_PAD_LEFT), 'phone_normalized' => '+9665512'.str_pad($n, 5, '0', STR_PAD_LEFT), 'status' => 'new', 'platform' => 'snapchat']);
            $lead->forceFill(['landing_form_id' => $form->id, 'qualified_at' => $qualified ? now() : null, 'won_at' => $won ? now() : null, 'merged_into_id' => $mergedInto])->save();
            $pkg = CustomField::firstOrCreate(['key' => 'package'], ['label' => 'الباقة', 'type' => 'select']);
            $free = CustomField::firstOrCreate(['key' => 'note'], ['label' => 'ملاحظة', 'type' => 'text']);

            if ($package !== null) {
                CustomFieldValue::create(['custom_field_id' => $pkg->id, 'lead_id' => $lead->id, 'value' => $package]);
            }

            if ($note !== null) {
                CustomFieldValue::create(['custom_field_id' => $free->id, 'lead_id' => $lead->id, 'value' => $note]);
            }
        });
    }

    public function test_spellings_fold_and_the_originals_are_kept(): void
    {
        $this->assertSame(FormAnswerAnalytics::fold('  الباقة الذهبيّة '), FormAnswerAnalytics::fold('الباقه الذهبية'));
        $this->assertSame('3 اشهر', FormAnswerAnalytics::fold('٣ أشهر'));

        foreach ([['1', 'الباقة الذهبية', true, true], ['2', 'الباقه الذهبيه', true, false], ['3', 'الباقة الذهبية', true, true], ['4', 'الباقة الفضية', false, false], ['5', 'الباقة الفضية', false, false], ['6', 'الباقة الفضية', true, false], ['7', null, false, false]] as [$n, $p, $q, $w]) {
            $this->lead($n, $p, $q, $w, "ملاحظة {$n}");
        }

        $r = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers?days=30")->assertOk()->json('data');
        $package = collect($r['fields'])->firstWhere('key', 'package');

        $this->assertSame(6, $package['answered']);
        $this->assertSame(1, $package['blank']);
        $this->assertSame(85.7, $package['answered_rate']);
        $this->assertCount(2, $package['answers']);
        $gold = $package['answers'][0];
        $this->assertSame(3, $gold['n']);
        $this->assertEquals(100, $gold['qualified_rate']);
        $this->assertCount(2, $gold['originals']);
        $this->assertSame('الباقة الذهبية', $package['best']);
        $this->assertSame(7, $r['totals']['unique']);
    }

    public function test_free_words_are_counted_and_never_listed(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            $this->lead((string) $i, null, false, false, "كلام حر {$i}");
        }

        $note = collect($this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertOk()->json('data.fields'))->firstWhere('key', 'note');

        $this->assertTrue($note['free_text']);
        $this->assertSame(14, $note['answered']);
        $this->assertSame([], $note['answers']);
    }

    public function test_a_repeat_registration_is_a_repeat_not_a_second_customer(): void
    {
        $this->lead('1', 'أ', false, false);
        $first = $this->asTenant($this->t['tenant'], fn () => Lead::first()->id);
        $this->lead('2', 'أ', false, false, null, $first);

        $totals = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertOk()->json('data.totals');

        $this->assertSame(2, $totals['received']);
        $this->assertSame(1, $totals['unique']);
        $this->assertSame(1, $totals['repeats']);
        $this->assertEquals(50, $totals['repeat_rate']);
    }

    public function test_another_workspace_reads_nothing_of_it(): void
    {
        $this->lead('1', 'الباقة الذهبية', true, true);

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertNotFound();
    }

    private function budgetLead(string $n, ?string $amount): void
    {
        $this->asTenant($this->t['tenant'], function () use ($n, $amount) {
            $form = LandingForm::where('uuid', $this->formId)->first();
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => '+9665514'.str_pad($n, 5, '0', STR_PAD_LEFT), 'phone_normalized' => '+9665514'.str_pad($n, 5, '0', STR_PAD_LEFT), 'status' => 'new']);
            $lead->forceFill(['landing_form_id' => $form->id, 'qualified_at' => (int) $n % 2 === 0 ? now() : null])->save();
            $budget = CustomField::firstOrCreate(['key' => 'budget'], ['label' => 'الميزانية', 'type' => 'number']);

            if ($amount !== null) {
                CustomFieldValue::create(['custom_field_id' => $budget->id, 'lead_id' => $lead->id, 'value' => $amount]);
            }
        });
    }

    public function test_every_answer_number_opens_a_list_of_its_own_length(): void
    {
        foreach ([['1', 'الباقة الذهبية'], ['2', 'الباقه الذهبيه'], ['3', 'الباقة الفضية'], ['4', null]] as [$n, $p]) {
            $this->lead($n, $p, false, false);
        }

        $data = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertOk()->json('data');
        $package = collect($data['fields'])->firstWhere('key', 'package');

        foreach ($package['answers'] as $group) {
            $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?'.http_build_query(['answer_form' => $this->formId, 'answer_field' => 'package', 'answer' => $group['ref'], 'date_from' => $data['range']['from'], 'date_to' => $data['range']['to']]))->assertOk();
            $this->assertSame($group['n'], (int) $list->json('meta.total'), $group['answer']);
        }
    }

    public function test_a_number_question_reads_in_bands_and_each_band_opens_its_people(): void
    {
        foreach (range(1, 8) as $i) {
            $this->budgetLead((string) $i, (string) ($i * 100000));
        }

        $this->budgetLead('9', null);
        $data = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertOk()->json('data');
        $budget = collect($data['fields'])->firstWhere('key', 'budget');

        $this->assertSame(8, $budget['answered']);
        $this->assertSame(1, $budget['blank']);
        $this->assertSame(8, array_sum(array_column($budget['bands'], 'n')));

        foreach ($budget['bands'] as $band) {
            $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?'.http_build_query(['answer_form' => $this->formId, 'answer_field' => 'budget', 'answer' => $band['ref'], 'date_from' => $data['range']['from'], 'date_to' => $data['range']['to']]))->assertOk();
            $this->assertSame($band['n'], (int) $list->json('meta.total'), $band['ref']);
        }
    }

    public function test_few_numbers_make_no_bands(): void
    {
        $this->budgetLead('1', '100');
        $this->budgetLead('2', '200');

        $budget = collect($this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->json('data.fields'))->firstWhere('key', 'budget');

        $this->assertSame([], $budget['bands']);
    }

    public function test_another_workspace_opens_no_list_of_it(): void
    {
        $this->lead('1', 'الباقة الذهبية', true, true);
        $ref = FormAnswerAnalytics::fold('الباقة الذهبية');

        $this->assertSame(1, (int) $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?'.http_build_query(['answer_form' => $this->formId, 'answer_field' => 'package', 'answer' => $ref]))->json('meta.total'));
        $this->assertSame(0, (int) $this->actingAs($this->rival['admin'])->getJson('/api/v1/leads?'.http_build_query(['answer_form' => $this->formId, 'answer_field' => 'package', 'answer' => $ref]))->assertOk()->json('meta.total'));
    }
}
