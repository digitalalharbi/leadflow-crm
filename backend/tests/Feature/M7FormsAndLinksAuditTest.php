<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormSchema;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\CustomField;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Forms, links and custom fields end to end, through the public door a visitor uses. One workspace's page, another workspace
 * beside it, and every claim checked from the outside (the API a person's screen reads), not from the model.
 *
 * Tenant isolation: test_another_workspace_gets_none_of_it.
 */
class M7FormsAndLinksAuditTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private TrackingLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([LeadCreated::class, LeadSignal::class]);
        $this->t = $this->provisionTenant('Audit Co');
        $this->rival = $this->provisionTenant('Rival Audit Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $this->asTenant($this->t['tenant'], fn () => CustomField::create(['key' => 'package', 'label' => 'الباقة', 'type' => 'select', 'options' => ['ذهبية', 'فضية']]));
        $form = $this->asTenant($this->t['tenant'], fn () => LandingForm::create([
            'project_id' => $project->id, 'name' => 'نموذج', 'status' => 'published', 'headline' => 'عنوان', 'cta_label' => 'سجّل', 'consent_required' => false,
            'fields' => app(FormSchema::class)->normalize([
                ['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'required' => true, 'mapping' => 'lead.full_name'],
                ['key' => 'mobile', 'type' => 'phone', 'label' => 'الجوال', 'required' => true, 'mapping' => 'lead.phone'],
                ['key' => 'package', 'type' => 'select', 'label' => 'الباقة', 'mapping' => 'custom.package', 'options' => [['value' => 'ذهبية', 'label' => 'ذهبية'], ['value' => 'فضية', 'label' => 'فضية']]],
            ]),
        ]));
        $this->link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'aud'.random_int(100000, 999999), 'name' => 'إعلان تيك توك', 'channel' => 'tiktok', 'mode' => 'landing', 'landing_form_id' => $form->id,
            'project_id' => $project->id, 'utm_source' => 'tiktok', 'utm_medium' => 'paid_social', 'utm_campaign' => 'dec_launch',
        ]));
    }

    private function submit(array $answers, array $extra = [])
    {
        return $this->postJson('/api/v1/public/landing/'.$this->link->token.'/submit', $extra + [
            'submission_id' => (string) str()->uuid(), 'answers' => $answers,
            'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
        ]);
    }

    private function leads()
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::query()->get());
    }

    public function test_a_custom_answer_reaches_the_lead_the_list_the_report_and_the_export_with_one_count(): void
    {
        foreach ([['ا', '0551230001', 'ذهبية'], ['ب', '0551230002', 'ذهبية'], ['ج', '0551230003', 'فضية'], ['د', '0551230004', null]] as [$name, $phone, $package]) {
            $this->submit(['name' => $name, 'mobile' => $phone] + ($package === null ? [] : ['package' => $package]))->assertOk();
        }
        $this->assertCount(4, $this->leads());
        $admin = $this->t['admin'];

        // The lead shows the answer; the lead who did not answer shows none (absent, not a blank or zero).
        $answered = $this->leads()->firstWhere('full_name', 'ا');
        $silent = $this->leads()->firstWhere('full_name', 'د');
        $this->assertSame('ذهبية', $this->actingAs($admin)->getJson("/api/v1/leads/{$answered->uuid}")->assertOk()->json('data.lead.custom_fields.0.value'));
        $this->assertSame([], $this->actingAs($admin)->getJson("/api/v1/leads/{$silent->uuid}")->assertOk()->json('data.lead.custom_fields'));

        // The report: every row's count is the length of the list it opens, the unanswered row has no link and no value.
        $rows = collect($this->actingAs($admin)->getJson('/api/v1/analytics/breakdown?dimension=cf:package')->assertOk()->json('data.rows'));
        $this->assertSame(['ذهبية' => 2, 'فضية' => 1], $rows->whereNotNull('value')->pluck('count', 'value')->all());
        $this->assertSame(1, $rows->firstWhere('value', null)['count'], 'the one who did not answer is counted apart');

        foreach ($rows->whereNotNull('href') as $row) {
            $this->assertSame($row['count'], $this->actingAs($admin)->getJson('/api/v1'.$row['href'].'&per_page=100')->assertOk()->json('meta.total'), "{$row['value']}: the number is the length of its list");
        }

        // The export carries the answer as its own column.
        $csv = $this->actingAs($admin)->get('/api/v1/leads/export')->streamedContent();
        $this->assertStringContainsString('الباقة', $csv);
        $this->assertStringContainsString('فضية', $csv);
    }

    /** @return array<string,array{0:string}> */
    public static function fiveWays(): array
    {
        return ['local' => ['0551234567'], 'bare' => ['551234567'], 'international' => ['966551234567'], 'plus spaced' => ['+966 55 123 4567'], 'arabic digits' => ['٠٥٥١٢٣٤٥٦٧']];
    }

    #[DataProvider('fiveWays')]
    public function test_the_same_phone_written_five_ways_is_one_lead_through_the_public_form(string $spelling): void
    {
        // The first arrival writes it one way; each spelling after it is the same person.
        $this->submit(['name' => 'سلمان', 'mobile' => '0551234567'])->assertOk();
        $this->submit(['name' => 'سلمان', 'mobile' => $spelling])->assertOk();

        $this->assertCount(1, $this->leads(), "{$spelling} made a second lead");
        $this->assertSame('+966551234567', $this->leads()->first()->phone_normalized);
    }

    public function test_the_links_marks_reach_the_lead_as_attribution_keys_and_the_lead_is_found_under_the_link(): void
    {
        $this->submit(['name' => 'سلمان', 'mobile' => '0551230010'])->assertOk();
        $lead = $this->leads()->first();

        $this->assertSame(['tiktok', 'paid_social', 'dec_launch'], [$lead->utm_source, $lead->utm_medium, $lead->utm_campaign]);
        $this->assertSame('tiktok', $lead->platform);
        $this->assertSame(1, $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?tracking_link[]='.$this->link->uuid)->assertOk()->json('meta.total'));
    }

    public function test_the_hidden_field_makes_no_lead_and_a_burst_is_slowed(): void
    {
        $this->submit(['name' => 'روبوت', 'mobile' => '0551230020'], ['website' => 'http://spam.example'])->assertOk();
        $this->assertCount(0, $this->leads(), 'a bot is thanked and nothing is made');

        RateLimiter::clear('ls:127.0.0.1:'.$this->link->token);
        $codes = [];

        for ($i = 0; $i < 33; $i++) {
            $codes[] = $this->submit(['name' => 'س', 'mobile' => '0551230021'], ['submission_id' => (string) str()->uuid()])->status();
        }

        $this->assertContains(429, $codes, 'more than thirty a minute from one caller is refused');
        $this->assertSame(200, $codes[0]);
        $this->assertCount(1, $this->leads(), 'and the burst was still one person');
    }

    public function test_another_workspace_gets_none_of_it(): void
    {
        $this->submit(['name' => 'سلمان', 'mobile' => '0551230030', 'package' => 'ذهبية'])->assertOk();
        $lead = $this->leads()->first();

        $this->actingAs($this->rival['admin'])->getJson("/api/v1/leads/{$lead->uuid}")->assertNotFound();
        $this->assertSame(0, $this->actingAs($this->rival['admin'])->getJson('/api/v1/leads?tracking_link[]='.$this->link->uuid)->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->actingAs($this->rival['admin'])->getJson('/api/v1/analytics/breakdown?dimension=cf:package')->json('data.total') ?? 0);
        $this->assertStringNotContainsString('ذهبية', $this->actingAs($this->rival['admin'])->get('/api/v1/leads/export')->streamedContent());
        $this->assertCount(0, $this->asTenant($this->rival['tenant'], fn () => Lead::query()->get()));
    }
}
