<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Enums\IntegrationProvider;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * An answer is stored as question, answer and source form, so a form's quality can be read from the answers alone.
 *
 * Tenant isolation: test_another_workspace_reads_none_of_the_answers.
 */
class FormAnswerStructureTest extends TestCase
{
    use RefreshDatabase;

    private function ingest(array $t, array $data, array $custom, array $labels, ?int $version = null): Lead
    {
        Event::fake([LeadCreated::class, LeadSignal::class]);
        $in = IncomingLead::fromArray(IntegrationProvider::GenericWebhook, $data + ['custom' => $custom, 'custom_labels' => $labels] + ($version ? ['form_version_id' => $version] : []));
        $res = app(LeadIngestionService::class)->ingest($t['tenant'], $in);

        return $this->asTenant($t['tenant'], fn () => Lead::findOrFail($res->lead->id));
    }

    public function test_the_answer_keeps_its_question_and_form_and_an_unanswered_question_has_no_row(): void
    {
        $t = $this->provisionTenant('Struct A');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'م']));
        $uuid = $this->actingAs($t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'نموذج', 'project_id' => $project->uuid] + FormTemplates::get('investment_qualification'))->assertCreated()->json('data.form.id');
        $versionId = $this->asTenant($t['tenant'], fn () => LandingForm::where('uuid', $uuid)->firstOrFail()->versions()->value('id'));

        $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230201', 'form_id' => $uuid], ['package' => 'ذهبية', 'note' => ''], ['package' => 'أي باقة تناسبك؟', 'note' => 'ملاحظة'], $versionId);

        $row = $this->asTenant($t['tenant'], fn () => CustomFieldValue::where('lead_id', $lead->id)->get());
        $this->assertCount(1, $row, 'the unanswered question has no row: absent, not an empty or zero answer');
        $this->assertSame(['أي باقة تناسبك؟', 'ذهبية', $uuid, $versionId], [$row[0]->question, $row[0]->value, $row[0]->form_ref, $row[0]->form_version_id]);

        // The field is renamed later; the question the customer saw is still there.
        $this->asTenant($t['tenant'], fn () => CustomField::where('key', 'package')->update(['label' => 'الباقة']));
        $this->assertSame('أي باقة تناسبك؟', $this->asTenant($t['tenant'], fn () => CustomFieldValue::where('lead_id', $lead->id)->value('question')));

        // An ad platform's form: its own id, no version of ours.
        $ad = $this->ingest($t, ['full_name' => 'عميل ثان', 'phone' => '0551230202', 'form_id' => 'META-FORM-9'], ['package' => 'فضية'], ['package' => 'أي باقة تناسبك؟']);
        $r = $this->asTenant($t['tenant'], fn () => CustomFieldValue::where('lead_id', $ad->id)->first());
        $this->assertSame('META-FORM-9', $r->form_ref);
        $this->assertNull($r->form_version_id);
    }

    public function test_another_workspace_reads_none_of_the_answers(): void
    {
        $a = $this->provisionTenant('Struct B1');
        $b = $this->provisionTenant('Struct B2');
        $this->ingest($a, ['full_name' => 'عميل', 'phone' => '0551230203', 'form_id' => 'F-1'], ['package' => 'ذهبية'], ['package' => 'سؤال']);
        $this->ingest($b, ['full_name' => 'عميل', 'phone' => '0551230204', 'form_id' => 'F-1'], ['package' => 'فضية'], ['package' => 'سؤال']);

        $this->assertSame(['ذهبية'], $this->asTenant($a['tenant'], fn () => CustomFieldValue::where('form_ref', 'F-1')->pluck('value')->all()));
        $this->assertSame(['فضية'], $this->asTenant($b['tenant'], fn () => CustomFieldValue::where('form_ref', 'F-1')->pluck('value')->all()));
    }
}
