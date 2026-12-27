<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormTemplates;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * An answer read as lead quality: the average score, the qualified and won rates behind it, a group under five leads shown as a dash
 * (null, never zero), and the number equal to the list it opens.
 *
 * Tenant isolation: test_another_workspace_gets_an_empty_list_from_the_same_link.
 */
class FormAnswerExactLinkTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private string $formId;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class, LeadSignal::class]);
        $this->t = $this->provisionTenant('Quality Co');
        $this->rival = $this->provisionTenant('Rival Quality Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $this->formId = $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'جودة', 'project_id' => $project->uuid] + FormTemplates::get('investment_qualification'))->assertCreated()->json('data.form.id');
    }

    private function lead(string $answer, int $score, bool $qualified, bool $won, ?int $mergedInto = null, string $type = 'select'): void
    {
        $n = str_pad((string) ++$this->seq, 5, '0', STR_PAD_LEFT);
        $this->asTenant($this->t['tenant'], function () use ($answer, $score, $qualified, $won, $mergedInto, $n, $type) {
            $form = LandingForm::where('uuid', $this->formId)->first();
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => "+9665512{$n}", 'phone_normalized' => "+9665512{$n}", 'status' => $won ? 'won' : 'new', 'platform' => 'snapchat']);
            $lead->forceFill(['landing_form_id' => $form->id, 'score' => $score, 'qualified_at' => $qualified ? now() : null, 'won_at' => $won ? now() : null, 'merged_into_id' => $mergedInto])->save();
            $field = CustomField::firstOrCreate(['key' => 'package'], ['label' => 'الباقة', 'type' => $type]);
            CustomFieldValue::create(['custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => $answer]);
        });
    }

    private function answers(?array $as = null): array
    {
        $r = $this->actingAs($as ?? $this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers?days=30")->assertOk()->json('data.fields');

        return collect($r)->firstWhere('key', 'package')['answers'];
    }

    /** @return list<array{string,int}> */
    private function check(string $type, array $spec): void
    {
        foreach ($spec as [$answer, $times]) {
            for ($i = 0; $i < $times; $i++) {
                $this->lead($answer, 50, false, false, null, $type);
            }
        }

        $first = $this->asTenant($this->t['tenant'], fn () => Lead::first()->id);
        $this->lead(trim($spec[0][0]), 50, false, false, $first, $type); // a merged repeat: neither counted nor listed

        $answers = $this->answers();
        $this->assertNotEmpty($answers);

        foreach ($answers as $a) {
            $this->assertNotNull($a['href'], "{$type}: {$a['answer']} has no list");
            $total = (int) $this->actingAs($this->t['admin'])->getJson('/api/v1'.$a['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($a['n'], $total, "{$type}: {$a['answer']} is not its list");
        }
    }

    public function test_a_text_answer_equals_its_list_with_spelling_case_and_spaces(): void
    {
        $this->check('text', [['Gold', 3], [' gold ', 2], ['فضية', 4]]);
    }

    public function test_a_boolean_answer_equals_its_list(): void
    {
        $this->check('boolean', [['1', 4], ['0', 3]]);
    }

    public function test_a_select_answer_with_untrimmed_values_equals_its_list(): void
    {
        $this->check('select', [['ذهبية ', 3], ['ذهبية', 2], ['فضية', 1]]);
    }

    public function test_a_substring_of_an_answer_is_not_the_answer(): void
    {
        $this->lead('Gold', 50, false, false, null, 'text');
        $this->lead('Golden', 50, false, false, null, 'text');
        $gold = collect($this->answers())->firstWhere('answer', 'Gold');
        $this->assertSame(1, (int) $this->actingAs($this->t['admin'])->getJson('/api/v1'.$gold['href'].'&per_page=100')->assertOk()->json('meta.total'));
    }

    public function test_another_workspace_gets_an_empty_list_from_the_same_link(): void
    {
        $this->lead('Gold', 50, true, false, null, 'text');
        $href = $this->answers()[0]['href'];

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertNotFound();
        $this->assertSame(0, (int) $this->actingAs($this->rival['admin'])->getJson('/api/v1'.$href.'&per_page=100')->assertOk()->json('meta.total'));
    }
}
