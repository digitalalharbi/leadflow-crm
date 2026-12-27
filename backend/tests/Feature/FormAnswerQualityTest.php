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
 * Tenant isolation: test_another_workspace_reads_nothing_and_its_list_is_empty.
 */
class FormAnswerQualityTest extends TestCase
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

    private function lead(string $answer, int $score, bool $qualified, bool $won, ?int $mergedInto = null): void
    {
        $n = str_pad((string) ++$this->seq, 5, '0', STR_PAD_LEFT);
        $this->asTenant($this->t['tenant'], function () use ($answer, $score, $qualified, $won, $mergedInto, $n) {
            $form = LandingForm::where('uuid', $this->formId)->first();
            $lead = Lead::create(['full_name' => "عميل {$n}", 'phone' => "+9665512{$n}", 'phone_normalized' => "+9665512{$n}", 'status' => $won ? 'won' : 'new', 'platform' => 'snapchat']);
            $lead->forceFill(['landing_form_id' => $form->id, 'score' => $score, 'qualified_at' => $qualified ? now() : null, 'won_at' => $won ? now() : null, 'merged_into_id' => $mergedInto])->save();
            $field = CustomField::firstOrCreate(['key' => 'package'], ['label' => 'الباقة', 'type' => 'select']);
            CustomFieldValue::create(['custom_field_id' => $field->id, 'lead_id' => $lead->id, 'value' => $answer]);
        });
    }

    private function answers(?array $as = null): array
    {
        $r = $this->actingAs($as ?? $this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers?days=30")->assertOk()->json('data.fields');

        return collect($r)->firstWhere('key', 'package')['answers'];
    }

    public function test_a_group_of_five_is_read_and_a_group_of_four_is_a_dash(): void
    {
        foreach ([80, 60, 70, 90, 50] as $i => $score) {
            $this->lead('ذهبية', $score, $i < 3, $i < 1);
        }

        foreach ([10, 20, 30, 40] as $score) {
            $this->lead('فضية', $score, true, true);
        }

        $by = collect($this->answers())->keyBy('answer');
        $gold = $by['ذهبية']['quality'];
        $silver = $by['فضية']['quality'];

        $this->assertFalse($gold['suppressed']);
        $this->assertSame(70.0, (float) $gold['avg_score']);
        $this->assertEquals(60, $gold['qualified_rate']);
        $this->assertEquals(20, $gold['won_rate']);

        $this->assertTrue($silver['suppressed']);
        $this->assertNull($silver['avg_score']);
        $this->assertNull($silver['qualified_rate']);
        $this->assertNull($silver['won_rate']);
        $this->assertSame(4, $by['فضية']['n']);
    }

    public function test_a_lead_nobody_has_scored_is_left_out_of_the_average_not_counted_as_zero(): void
    {
        foreach ([80, 60, 0, 0, 0] as $score) {
            $this->lead('ذهبية', $score, false, false);
        }

        $q = $this->answers()[0]['quality'];

        $this->assertSame(70.0, (float) $q['avg_score']);

        foreach ([0, 0, 0, 0, 0] as $score) {
            $this->lead('بلا تقييم', $score, false, false);
        }

        $none = collect($this->answers())->firstWhere('answer', 'بلا تقييم')['quality'];
        $this->assertNull($none['avg_score']);
        $this->assertFalse($none['suppressed']);
    }

    public function test_every_number_equals_the_length_of_the_list_it_opens(): void
    {
        foreach ([['الباقة الذهبية', 5], ['الباقه الذهبيه', 2], ['فضية', 6]] as [$answer, $times]) {
            for ($i = 0; $i < $times; $i++) {
                $this->lead($answer, 50, false, false);
            }
        }

        $first = $this->asTenant($this->t['tenant'], fn () => Lead::first()->id);
        $this->lead('فضية', 50, false, false, $first); // a repeat: neither counted nor listed

        $answers = $this->answers();
        $this->assertCount(2, $answers);

        foreach ($answers as $a) {
            $this->assertNotNull($a['href']);
            $total = (int) $this->actingAs($this->t['admin'])->getJson('/api/v1'.$a['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($a['n'], $total, "{$a['answer']} is not its list");
        }

        $this->assertSame(7, $answers[0]['n']);
    }

    public function test_another_workspace_reads_nothing_and_its_list_is_empty(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->lead('ذهبية', 50, true, false);
        }

        $href = $this->answers()[0]['href'];

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertNotFound();
        $this->assertSame(0, (int) $this->actingAs($this->rival['admin'])->getJson('/api/v1'.$href.'&per_page=100')->assertOk()->json('meta.total'));
    }
}
