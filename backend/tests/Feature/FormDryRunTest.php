<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The completion test: a page run with typed answers writes nothing, says what would happen, and is one workspace's own. */
class FormDryRunTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_dry_run_writes_nothing_names_the_gaps_and_foresees_a_returning_phone(): void
    {
        $t = $this->provisionTenant('DryRun Co');
        $rival = $this->provisionTenant('Rival DryRun Co');
        $project = $this->asTenant($t['tenant'], fn () => Project::create(['name' => 'النرجس']));
        $id = $this->actingAs($t['admin'])->postJson('/api/v1/tracking/forms', [
            'name' => 'تجربة', 'project_id' => $project->uuid, 'consent_required' => true,
            'fields' => [
                ['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'required' => true, 'mapping' => 'lead.full_name'],
                ['key' => 'mobile', 'type' => 'phone', 'label' => 'الجوال', 'required' => true, 'mapping' => 'lead.phone'],
            ],
            'layout' => ['sections' => [['rows' => [['columns' => [['fields' => ['name']], ['fields' => ['mobile']]]]]]]],
            'settings' => ['mode' => 'single', 'default_country' => 'SA'],
        ])->assertCreated()->json('data.form.id');
        $url = "/api/v1/tracking/forms/{$id}/dry-run";
        $before = Lead::withoutGlobalScopes()->count();

        $bad = $this->actingAs($t['admin'])->postJson($url, ['answers' => ['name' => 'سعد'], 'consent' => true])->assertOk()->json('data');
        $this->assertFalse($bad['ok']);
        $this->assertArrayHasKey('mobile', $bad['errors']);

        $noConsent = $this->actingAs($t['admin'])->postJson($url, ['answers' => ['name' => 'سعد', 'mobile' => '0512345678']])->assertOk()->json('data');
        $this->assertSame('required', $noConsent['errors']['consent']);

        $good = $this->actingAs($t['admin'])->postJson($url, ['answers' => ['name' => 'سعد', 'mobile' => '0512345678'], 'consent' => true])->assertOk()->json('data');
        $this->assertTrue($good['ok']);
        $this->assertFalse($good['written']);
        $this->assertSame('+966512345678', $good['lead']['phone']);
        $this->assertFalse($good['would_rejoin']);

        $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'سعد', 'phone_normalized' => '+966512345678', 'status' => 'new']));
        $again = $this->actingAs($t['admin'])->postJson($url, ['answers' => ['name' => 'سعد', 'mobile' => '+966 51 234 5678'], 'consent' => true])->assertOk()->json('data');
        $this->assertTrue($again['would_rejoin']);
        $this->assertSame($before + 1, Lead::withoutGlobalScopes()->count());

        // Another workspace cannot run, or even see, this page.
        $this->actingAs($rival['admin'])->postJson($url, ['answers' => [], 'consent' => true])->assertNotFound();
    }
}
