<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormTemplates;
use App\Models\CustomFieldValue;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A Saudi phone typed five ways in the public form is one customer: the answers of every attempt land on the one lead, the lead page
 * (the Customer 360 read) shows the workspace's own question, and another workspace sees neither the lead nor the answer.
 *
 * Tenant isolation: test_another_workspace_sees_neither_the_lead_nor_the_answer.
 */
class FormPhoneFiveWaysTest extends TestCase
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

    public function test_five_ways_of_writing_one_phone_are_one_lead_and_its_answer_shows_on_the_lead_page(): void
    {
        foreach (['0551230001', '551230001', '966551230001', '+966 55 123 0001', '٠٥٥١٢٣٠٠٠١'] as $i => $way) {
            $this->book($way, 'checkup', 'sun')->assertOk();
        }

        $uuid = $this->asTenant($this->t['tenant'], function () {
            $this->assertSame(1, Lead::query()->count(), 'five spellings of one number are one customer');

            return Lead::first()->uuid;
        });

        $lead = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads/{$uuid}")->assertOk()->json('data.lead');
        $this->assertSame('+966551230001', $lead['phone_normalized']);
        $answers = collect($lead['custom_fields'] ?? [])->pluck('value')->all();
        $this->assertContains('كشف', $answers);
    }

    public function test_another_workspace_sees_neither_the_lead_nor_the_answer(): void
    {
        $this->book('0551230001', 'checkup')->assertOk();
        $uuid = $this->asTenant($this->t['tenant'], fn () => Lead::first()->uuid);

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/leads/{$uuid}")->assertNotFound();
        $this->asTenant($this->rival['tenant'], fn () => $this->assertSame(0, CustomFieldValue::query()->count()));
    }
}
