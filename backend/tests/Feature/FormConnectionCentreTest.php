<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Campaigns\Adapters\MetaAdsAdapter;
use App\Enums\IntegrationProvider;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\AdAccount;
use App\Models\AdConnection;
use App\Models\Lead;
use App\Models\LeadFormMapping;
use App\Models\Project;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Choosing a platform's form after the approval, trying its mapping on a sample before it is saved, and the queue of forms whose
 * leads arrived with nobody having tied them to a project.
 */
class FormConnectionCentreTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests are about forms and mappings, not about what a new lead sets off.
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class]);
        $this->a = $this->provisionTenant('Alpha');
        $this->b = $this->provisionTenant('Beta');
        $this->project = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'رواق']));
    }

    private function arrive(array $tenant, string $form, string $phone, array $raw = [], ?string $name = null): Lead
    {
        $data = ['full_name' => 'عميل', 'phone' => $phone, 'form_id' => $form] + ($name ? ['form_name' => $name] : []);

        return app(LeadIngestionService::class)->ingest($tenant['tenant'], IncomingLead::fromArray(IntegrationProvider::Meta, $data, $raw))->lead;
    }

    private function url(string $tail = ''): string
    {
        return "/api/v1/projects/{$this->project->uuid}/lead-sources{$tail}";
    }

    public function test_a_form_with_leads_and_no_mapping_waits_in_the_queue_until_it_is_tied_to_a_project(): void
    {
        $this->arrive($this->a, 'F1', '0557000001', [], 'نموذج الفلل');
        $this->arrive($this->a, 'F1', '0557000002');

        $queue = $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/unmapped-forms')->assertOk()->json('data');
        $this->assertSame(1, $queue['total']);
        $this->assertSame(2, $queue['forms'][0]['leads']);
        $this->assertSame(2, $queue['forms'][0]['leads_without_project']);
        $this->assertSame('F1', $queue['forms'][0]['form_ref']);

        $made = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings'), ['provider' => 'meta', 'form_ref' => 'F1', 'adopt_existing' => true])->assertCreated()->json('data');
        $this->assertSame(2, $made['adopted']);
        $this->assertSame(2, $this->asTenant($this->a['tenant'], fn () => Lead::where('project_id', $this->project->id)->count()));
        $this->assertSame(0, $this->actingAs($this->a['admin'])->getJson('/api/v1/integrations/unmapped-forms')->json('data.total'));
    }

    public function test_adopting_never_takes_a_lead_another_project_already_holds(): void
    {
        $other = $this->asTenant($this->a['tenant'], fn () => Project::create(['name' => 'أخرى']));
        $held = $this->arrive($this->a, 'F2', '0557000003');
        $this->asTenant($this->a['tenant'], fn () => Lead::query()->whereKey($held->id)->update(['project_id' => $other->id]));
        $this->arrive($this->a, 'F2', '0557000004');

        $made = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings'), ['provider' => 'meta', 'form_ref' => 'F2', 'adopt_existing' => true])->assertCreated()->json('data');

        $this->assertSame(1, $made['adopted']);
        $this->assertSame($other->id, $this->asTenant($this->a['tenant'], fn () => Lead::find($held->id)->project_id));
    }

    public function test_another_company_sees_neither_the_queue_nor_the_forms_nor_can_it_preview(): void
    {
        $this->arrive($this->a, 'F3', '0557000005');

        $this->assertSame(0, $this->actingAs($this->b['admin'])->getJson('/api/v1/integrations/unmapped-forms')->json('data.total'));
        $this->actingAs($this->b['admin'])->getJson($this->url('/forms?provider=meta'))->assertNotFound();
        $this->actingAs($this->b['admin'])->postJson($this->url('/mappings/preview'), ['provider' => 'meta', 'form_ref' => 'F3'])->assertNotFound();
    }

    public function test_the_forms_list_merges_what_the_platform_lists_with_what_already_arrived_and_says_where_each_one_stands(): void
    {
        $this->asTenant($this->a['tenant'], function () {
            AdConnection::create(['platform' => 'meta', 'credentials' => ['access_token' => 'tok'], 'is_active' => true]);
            AdAccount::create(['platform' => 'meta', 'external_id' => '999', 'name' => 'Main']);
            $other = Project::create(['name' => 'أخرى']);
            LeadFormMapping::create(['project_id' => $other->id, 'provider' => 'meta', 'form_ref' => 'TAKEN', 'is_active' => true]);
        });
        $this->partialMock(MetaAdsAdapter::class, function ($m) {
            $m->shouldReceive('isConfigured')->andReturn(true);
            $m->shouldReceive('leadForms')->andReturn([['external_id' => 'NEW', 'name' => 'نموذج جديد', 'status' => 'ACTIVE'], ['external_id' => 'TAKEN', 'name' => 'محجوز', 'status' => 'ACTIVE']]);
        });
        $this->arrive($this->a, 'SEEN', '0557000006');

        $forms = collect($this->actingAs($this->a['admin'])->getJson($this->url('/forms?provider=meta'))->assertOk()->json('data.forms'))->keyBy('form_ref');

        $this->assertSame('unmapped', $forms['NEW']['state']);
        $this->assertSame('approved', $forms['NEW']['origin']);
        $this->assertSame('mapped_elsewhere', $forms['TAKEN']['state']);
        $this->assertNull($forms['TAKEN']['mapping_id']);
        $this->assertSame('seen', $forms['SEEN']['origin']);
        $this->assertSame(1, $forms['SEEN']['leads']);
        // Another project's name is never put in the list.
        $this->assertStringNotContainsString('أخرى', json_encode($forms->all(), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_platform_that_lists_nothing_answers_honestly_instead_of_an_empty_promise(): void
    {
        $r = $this->actingAs($this->a['admin'])->getJson($this->url('/forms?provider=snapchat'))->assertOk()->json('data');

        $this->assertSame('not_connected', $r['error']);
        $this->assertSame([], $r['forms']);
    }

    public function test_the_preview_reads_a_typed_sample_writes_nothing_and_says_whether_it_would_be_accepted(): void
    {
        $before = $this->asTenant($this->a['tenant'], fn () => [Lead::count(), LeadFormMapping::count()]);
        $mapping = ['الجوال' => 'phone', 'الاسم' => 'full_name'];

        $ok = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings/preview'), [
            'provider' => 'meta', 'form_ref' => 'P1', 'field_mapping' => $mapping,
            'sample' => ['الاسم' => 'سارة', 'الجوال' => '٠٥٥٧٠٠٠٠٠٧', 'المدينة' => 'جدة', 'أوافق على الشروط' => 'نعم'],
        ])->assertOk()->json('data');

        $this->assertSame('provided', $ok['sample_from']);
        $this->assertTrue($ok['accepted']);
        $this->assertSame('+966557000007', $ok['phone_normalised']);
        $this->assertFalse($ok['matches_existing']);
        $this->assertSame(['المدينة', 'أوافق على الشروط'], $ok['unmapped_questions']);
        $this->assertSame('city', $ok['suggested_mapping']['المدينة']);
        $this->assertSame(['question' => 'أوافق على الشروط', 'mapped' => false], $ok['consent']);

        $bad = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings/preview'), ['provider' => 'meta', 'form_ref' => 'P1', 'field_mapping' => $mapping, 'sample' => ['الاسم' => 'سارة', 'الجوال' => '12']])->json('data');
        $this->assertFalse($bad['accepted']);
        $this->assertSame('phone_invalid', $bad['reason']);

        $this->assertSame($before, $this->asTenant($this->a['tenant'], fn () => [Lead::count(), LeadFormMapping::count()]));
    }

    public function test_a_known_number_is_reported_as_known_never_as_whose(): void
    {
        $this->arrive($this->a, 'P2', '0557000008');

        $r = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings/preview'), ['provider' => 'meta', 'form_ref' => 'P2', 'field_mapping' => ['tel' => 'phone'], 'sample' => ['tel' => '966557000008']])->json('data');

        $this->assertTrue($r['matches_existing']);
        $this->assertArrayNotHasKey('lead', $r);
    }

    public function test_with_no_sample_the_preview_reads_question_names_of_stored_leads_and_never_their_answers(): void
    {
        $this->arrive($this->a, 'P3', '0557000009', ['field_data' => [['name' => 'phone_number', 'values' => ['0557000009']], ['name' => 'secret_salary', 'values' => ['99999']]]]);

        $r = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings/preview'), ['provider' => 'meta', 'form_ref' => 'P3', 'field_mapping' => ['phone_number' => 'phone']])->assertOk();

        $this->assertSame('stored', $r->json('data.sample_from'));
        $this->assertContains('secret_salary', $r->json('data.unmapped_questions'));
        $this->assertStringNotContainsString('99999', $r->getContent());
        $this->assertStringNotContainsString('0557000009', $r->getContent());
    }

    public function test_a_mapping_that_names_no_phone_or_email_is_flagged_before_it_loses_every_lead(): void
    {
        $r = $this->actingAs($this->a['admin'])->postJson($this->url('/mappings/preview'), ['provider' => 'meta', 'form_ref' => 'P4', 'field_mapping' => ['x' => 'city'], 'sample' => ['x' => 'جدة']])->json('data');

        $this->assertFalse($r['accepted']);
        $this->assertSame('no_identity', $r['reason']);
    }
}
