<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Tracking\Forms\FormAnswerAnalytics;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Enums\IntegrationProvider;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\LandingForm;
use App\Models\LandingFormVersion;
use App\Models\Lead;
use App\Models\LeadSourceEvent;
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

    private function version(array $t, LandingForm $form, int $n): LandingFormVersion
    {
        return $this->asTenant($t['tenant'], fn () => LandingFormVersion::create(['landing_form_id' => $form->id, 'version' => $n, 'snapshot' => ['fields' => []], 'checksum' => "c{$n}", 'published_at' => now()]));
    }

    public function test_the_answer_keeps_its_question_and_form_and_an_unanswered_question_has_no_row(): void
    {
        $t = $this->provisionTenant('Struct A');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'م']));
        $uuid = $this->actingAs($t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'نموذج', 'project_id' => $project->uuid] + FormTemplates::get('investment_qualification'))->assertCreated()->json('data.form.id');
        $versionId = $this->version($t, $this->asTenant($t['tenant'], fn () => LandingForm::where('uuid', $uuid)->firstOrFail()), 1)->id;
        $this->assertNotNull($versionId, 'a real version, not an empty one');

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

    public function test_answers_are_grouped_by_version_without_mixing_two_and_the_absent_is_null(): void
    {
        $t = $this->provisionTenant('Struct V');
        $rival = $this->provisionTenant('Struct V2');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'م']));
        $uuid = $this->actingAs($t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'نموذج', 'project_id' => $project->uuid] + FormTemplates::get('investment_qualification'))->assertCreated()->json('data.form.id');
        $form = $this->asTenant($t['tenant'], fn () => LandingForm::where('uuid', $uuid)->firstOrFail());
        $v1 = $this->version($t, $form, 1);
        $v2 = $this->version($t, $form, 2);
        $v3 = $this->version($t, $form, 3);

        // Two customers through version 1 (one answers), one through version 2 (answers); the old question is worded differently in each.
        foreach ([['0551230301', 'سؤال قديم', 'أ', $v1], ['0551230302', null, null, $v1], ['0551230303', 'سؤال جديد', 'ب', $v2]] as [$phone, $q, $a, $v]) {
            $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => $phone, 'form_id' => $uuid], $a === null ? [] : ['package' => $a], $q === null ? [] : ['package' => $q], $v->id);
            $this->asTenant($t['tenant'], fn () => LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'landing_form', 'platform' => 'landing_page', 'form_version_id' => $v->id, 'received_at' => now(), 'provider_lead_id' => 's'.$phone]));
        }

        $r = $this->asTenant($t['tenant'], fn () => app(FormAnswerAnalytics::class)->byVersion($form, now()->subDay(), now()->addDay()));
        $byId = collect($r['versions'])->keyBy('id');

        $one = $byId[$v1->uuid];
        $this->assertSame(2, $one['leads']);
        $this->assertSame([['key' => 'package', 'question' => 'سؤال قديم', 'answered' => 1, 'rate' => 50.0]], $one['questions'], 'version 1 counts only its own answer and its own wording');
        $two = $byId[$v2->uuid];
        $this->assertSame([['key' => 'package', 'question' => 'سؤال جديد', 'answered' => 1, 'rate' => 100.0]], $two['questions']);
        $this->assertSame(['leads' => 0, 'questions' => []], ['leads' => $byId[$v3->uuid]['leads'], 'questions' => $byId[$v3->uuid]['questions']], 'a version nobody used has no questions and no rate');
        $this->assertSame([], $r['unversioned']);

        $rivalRead = $this->asTenant($rival['tenant'], fn () => app(FormAnswerAnalytics::class)->byVersion($form, now()->subDay(), now()->addDay()));
        $this->assertSame([], $rivalRead['versions'], "another workspace cannot read this form's versions");
    }
}
