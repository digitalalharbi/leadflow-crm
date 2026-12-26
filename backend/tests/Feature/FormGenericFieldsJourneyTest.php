<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormTemplates;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A dental clinic, not a property developer: the form asks which service and which day, and nothing in the product knows those
 * questions. Each answer must arrive as the workspace's own custom field on the one lead the phone makes, and no other
 * workspace may see the field or the value.
 *
 * Tenant isolation: test_another_workspace_has_neither_the_field_nor_the_answer.
 */
class FormGenericFieldsJourneyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private TrackingLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->t = $this->provisionTenant('Clinic Co');
        $this->rival = $this->provisionTenant('Rival Clinic Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'عيادة']));

        $d = FormTemplates::get('investment_qualification');
        $keep = ['name', 'mobile', 'project', 'unit', 'source'];
        $d['fields'] = array_values(array_filter($d['fields'], fn ($f) => in_array($f['key'], $keep, true)));
        $d['fields'][] = ['key' => 'service', 'type' => 'select', 'label' => 'الخدمة', 'mapping' => 'custom.service_type', 'required' => true, 'hidden' => false,
            'options' => [['value' => 'checkup', 'label' => 'كشف'], ['value' => 'cleaning', 'label' => 'تنظيف'], ['value' => 'braces', 'label' => 'تقويم']]];
        $d['fields'][] = ['key' => 'day', 'type' => 'select', 'label' => 'اليوم المفضل', 'mapping' => 'custom.preferred_day', 'required' => false, 'hidden' => false,
            'options' => [['value' => 'sun', 'label' => 'الأحد'], ['value' => 'mon', 'label' => 'الاثنين']]];
        $d['settings']['mode'] = 'single';
        $d['layout'] = ['sections' => [['rows' => array_map(fn ($f) => ['columns' => [['fields' => [$f['key']]]]], array_values(array_filter($d['fields'], fn ($f) => empty($f['hidden']))))]]];
        $d['settings']['signals'] = [];

        $id = $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'حجز', 'project_id' => $project->uuid] + $d)->assertCreated()->json('data.form.id');
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$id}/publish")->assertOk();
        $form = $this->asTenant($this->t['tenant'], fn () => LandingForm::where('uuid', $id)->first());
        $this->link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'cln'.random_int(100000, 999999), 'name' => 'إعلان', 'channel' => 'snapchat', 'mode' => 'landing', 'landing_form_id' => $form->id, 'project_id' => $project->id,
        ]));
    }

    private function book(string $phone, string $service, ?string $day = null)
    {
        return $this->postJson('/api/v1/public/landing/'.$this->link->token.'/submit', [
            'submission_id' => (string) str()->uuid(), 'consent' => true,
            'answers' => array_filter(['name' => 'عميل', 'mobile' => $phone, 'service' => $service, 'day' => $day]),
            'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
        ]);
    }

    public function test_the_clinics_own_questions_arrive_as_its_own_fields_on_one_lead(): void
    {
        $this->book('0551230001', 'checkup', 'sun')->assertOk();
        $this->book('966551230001', 'checkup', 'sun')->assertOk();
        $this->book('0551230002', 'braces')->assertOk();

        $this->asTenant($this->t['tenant'], function () {
            $this->assertSame(2, Lead::query()->count(), 'the same phone twice is one customer');
            $fields = CustomField::query()->pluck('key')->all();
            $this->assertContains('service_type', $fields);
            $this->assertContains('preferred_day', $fields);

            $service = CustomField::where('key', 'service_type')->first();
            $values = CustomFieldValue::where('custom_field_id', $service->id)->pluck('value')->sort()->values()->all();
            $this->assertCount(2, $values);
            $this->assertEqualsCanonicalizing(['كشف', 'تقويم'], $values);
        });
    }

    public function test_another_workspace_has_neither_the_field_nor_the_answer(): void
    {
        $this->book('0551230001', 'checkup', 'sun')->assertOk();

        $this->asTenant($this->rival['tenant'], function () {
            $this->assertSame(0, CustomField::query()->count());
            $this->assertSame(0, CustomFieldValue::query()->count());
            $this->assertSame(0, Lead::query()->count());
        });
    }
}
