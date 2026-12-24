<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FieldPresets;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Models\LandingForm;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * A page's life: published versions are kept and can be put back as the DRAFT (never silently live), the address people share is `/p/<slug>`,
 * a paused page vanishes, one phone cannot flood a form, and the generic templates and presets are real.
 * Tenant isolation: `test_a_rivals_version_cannot_be_restored_here`.
 */
class LandingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Lifecycle Co');
        $this->rival = $this->provisionTenant('Rival Lifecycle Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع الاختبار']));
        $d = FormTemplates::get('service_lead');
        $this->formId = $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'خدمة', 'project_id' => $project->uuid, 'headline' => 'الإصدار الأول', 'slug' => 'life-test-page', 'page' => ['template' => 'service_offer']] + $d)->assertCreated()->json('data.form.id');
    }

    private function publish(): array
    {
        return $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->formId}/publish")->assertOk()->json('data.form');
    }

    private function versions(): array
    {
        return $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/versions")->assertOk()->json('data.versions');
    }

    public function test_restoring_a_version_puts_it_back_as_the_draft_and_leaves_the_live_one_alone(): void
    {
        $this->publish();
        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/forms/{$this->formId}", ['headline' => 'الإصدار الثاني'])->assertOk();
        $this->publish();

        $one = collect($this->versions())->firstWhere('version', 1);
        $this->assertFalse($one['is_live']);

        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->formId}/versions/{$one['id']}/restore")
            ->assertOk()
            ->assertJsonPath('data.form.headline', 'الإصدار الأول')
            ->assertJsonPath('data.form.has_unpublished_changes', true)
            ->assertJsonPath('data.form.published_version.version', 2);

        $this->assertDatabaseHas('audit_logs', ['action' => 'landing_form.version_restored']);
    }

    public function test_a_rivals_version_cannot_be_restored_here(): void
    {
        $this->publish();
        $theirs = $this->actingAs($this->rival['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'خدمة', 'headline' => 'سرّي'] + FormTemplates::get('service_lead'))->assertCreated()->json('data.form.id');
        $this->actingAs($this->rival['admin'])->postJson("/api/v1/tracking/forms/{$theirs}/publish")->assertOk();
        $theirVersion = $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$theirs}/versions")->json('data.versions.0.id');

        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->formId}/versions/{$theirVersion}/restore")->assertNotFound();
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$theirs}/versions/{$theirVersion}/restore")->assertNotFound();
        $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$theirs}/versions")->assertNotFound();
    }

    public function test_the_shared_address_is_the_p_path(): void
    {
        $this->publish();

        $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}")->assertOk()->assertJsonPath('data.form.public_path', '/p/life-test-page');
    }

    public function test_a_paused_page_answers_not_found_to_the_public(): void
    {
        $this->publish();
        $this->getJson('/api/v1/public/landing/life-test-page')->assertOk();

        $this->actingAs($this->t['admin'])->patchJson("/api/v1/tracking/forms/{$this->formId}", ['status' => 'paused'])->assertOk();
        $this->getJson('/api/v1/public/landing/life-test-page')->assertNotFound();
    }

    public function test_the_generic_templates_and_presets_exist_and_are_complete(): void
    {
        foreach (['service_lead', 'appointment_request'] as $key) {
            $d = FormTemplates::get($key);
            $this->assertNotEmpty($d['fields'], $key);
            $this->assertContains('lead.phone', array_column($d['fields'], 'mapping'), $key.' must collect a phone');
        }
        $keys = array_column(FieldPresets::all(), 'key');
        foreach (['budget_range', 'interested_unit', 'preferred_time'] as $preset) {
            $this->assertContains($preset, $keys);
        }
    }

    public function test_one_phone_cannot_flood_one_form(): void
    {
        $this->publish();
        $form = $this->asTenant($this->t['tenant'], fn () => LandingForm::where('uuid', $this->formId)->firstOrFail());
        $link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'flood'.random_int(100000, 999999), 'name' => 'إعلان', 'channel' => 'snapchat', 'mode' => 'landing', 'landing_form_id' => $form->id, 'project_id' => $form->project_id,
        ]));
        config(['integrations.landing.phone_per_hour' => 2]);
        RateLimiter::clear('x');

        $fields = collect($form->fields)->pluck('key')->all();
        $phoneKey = collect($form->fields)->firstWhere('mapping', 'lead.phone')['key'];
        $nameKey = collect($form->fields)->firstWhere('mapping', 'lead.full_name')['key'];
        $send = fn () => $this->postJson('/api/v1/public/landing/'.$link->token.'/submit', [
            'submission_id' => (string) str()->uuid(), 'consent' => true, 'answers' => [$nameKey => 'عميل', $phoneKey => '0551234567'],
            'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
        ]);

        $this->assertNotEmpty($fields);
        $send()->assertOk();
        $send()->assertOk();
        $send()->assertStatus(429);
        $this->assertTrue(TrackingEvent::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('event_type', 'form_rejected')->get()
            ->contains(fn ($e) => ($e->meta['reason'] ?? null) === 'rate_limit'));
    }
}
