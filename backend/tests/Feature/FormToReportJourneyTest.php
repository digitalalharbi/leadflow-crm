<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormSignals;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Events\LeadSignal;
use App\Models\LandingForm;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The customer entry point end to end: a published form behind a tracking link takes the same Saudi phone written five ways,
 * and the workspace ends with ONE lead that carries its link, campaign and UTM from the moment of capture, is handed to a person,
 * tells that person once (a re-sent submission tells nobody again), and is counted by the links centre as the same one lead the
 * leads list shows.
 *
 * Tenant isolation: test_another_workspace_sees_none_of_it reads the same surfaces as the rival workspace.
 */
class FormToReportJourneyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private Project $project;

    private TrackingLink $link;

    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Journey Form Co');
        $this->rival = $this->provisionTenant('Rival Journey Form Co');
        $this->t['tenant']->settings->forceFill(['assignment_mode' => 'round_robin'])->save();
        $this->makeUser($this->t['tenant']);
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));

        $d = FormTemplates::get('investment_qualification');
        $d['settings']['mode'] = 'single';
        $d['layout'] = ['sections' => [['rows' => array_map(fn ($f) => ['columns' => [['fields' => [$f['key']]]]], array_values(array_filter($d['fields'], fn ($f) => empty($f['hidden']))))]]];
        $d['fields'][] = ['key' => 'guests', 'type' => 'repeater', 'label' => 'المرافقون', 'mapping' => 'custom.companions', 'required' => false, 'hidden' => false, 'repeater' => [
            'subfields' => [['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'required' => true], ['key' => 'mobile', 'type' => 'phone', 'label' => 'الجوال']],
            'min_rows' => 0, 'max_rows' => 3, 'default_rows' => 1,
        ]];
        $d['layout']['sections'][0]['rows'][] = ['columns' => [['fields' => ['guests']]]];
        $d['settings']['thanks'] = ['actions' => [['type' => 'whatsapp', 'label' => 'واتساب', 'value' => '+966551112222']], 'redirect_url' => null, 'redirect_delay' => 5];

        $this->formId = $this->actingAs($this->t['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'تأهيل', 'project_id' => $this->project->uuid] + $d)->assertCreated()->json('data.form.id');
        $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->formId}/publish")->assertOk();

        $form = $this->asTenant($this->t['tenant'], fn () => LandingForm::where('uuid', $this->formId)->first());
        $this->link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'sub'.random_int(100000, 999999), 'name' => 'إعلان', 'channel' => 'meta', 'mode' => 'landing', 'landing_form_id' => $form->id,
            'project_id' => $this->project->id, 'utm_source' => 'meta', 'utm_medium' => 'paid_social', 'utm_campaign' => 'invest_oct',
        ]));
    }

    private function answers(array $o = []): array
    {
        return array_merge(['name' => 'سلمان', 'mobile' => '0551234567', 'budget' => 2500000, 'financing' => 'cash', 'timeline' => 'now', 'horizon' => 'mid',
            'priorities' => ['return' => 'high', 'location' => 'mid']], $o);
    }

    private function sendForm(array $answers, array $extra = [])
    {
        return $this->postJson('/api/v1/public/landing/'.$this->link->token.'/submit', $extra + [
            'submission_id' => (string) str()->uuid(), 'consent' => true, 'answers' => $answers,
            'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
        ]);
    }

    private function newestLead(): ?Lead
    {
        return $this->asTenant($this->t['tenant'], fn () => Lead::query()->latest('id')->first());
    }

    private function submit(string $phone, ?string $submissionId = null)
    {
        return $this->postJson('/api/v1/public/landing/'.$this->link->token.'/submit', [
            'submission_id' => $submissionId ?? (string) str()->uuid(), 'consent' => true,
            'answers' => ['name' => 'سلمان', 'mobile' => $phone, 'budget' => 2500000, 'financing' => 'cash', 'timeline' => 'now', 'horizon' => 'mid', 'priorities' => ['return' => 'high', 'location' => 'mid']],
            'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
        ]);
    }

    public function test_one_phone_in_five_spellings_is_one_lead_that_keeps_its_source_and_reaches_the_report_as_one(): void
    {
        foreach (['0551234567', '551234567', '966551234567', '+966 55 123 4567', '٠٥٥١٢٣٤٥٦٧'] as $phone) {
            $this->submit($phone)->assertOk();
        }

        $leads = $this->asTenant($this->t['tenant'], fn () => Lead::query()->get());
        $this->assertCount(1, $leads, 'five spellings, one customer');
        $lead = $leads->first();

        $this->assertSame($this->link->id, (int) $lead->first_touch_link_id, 'the link that brought them');
        $this->assertSame($this->project->id, (int) $lead->project_id);
        $this->assertNotNull($lead->assigned_to, 'handed to a person at capture');

        // The number on the links centre is the number in the leads list.
        $centre = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        $this->assertSame(1, $centre['unknown']['claimed'], 'the one lead is claimed by its link, not left unknown');
        $this->assertSame(0, $centre['unknown']['leads']);
        $this->assertSame(1, $centre['counts']['leads']);
        $listed = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads')->assertOk()->json('meta.total');
        $this->assertSame(1, $listed);
    }

    public function test_a_re_sent_submission_makes_no_second_lead_and_no_second_alert(): void
    {
        $id = (string) str()->uuid();
        $this->submit('0551234567', $id)->assertOk();
        $told = $this->asTenant($this->t['tenant'], fn () => DatabaseNotification::query()->count());

        $this->submit('0551234567', $id)->assertOk();
        $this->submit('+966551234567')->assertOk();

        $this->assertCount(1, $this->asTenant($this->t['tenant'], fn () => Lead::query()->get()));
        $this->assertSame($told, $this->asTenant($this->t['tenant'], fn () => DatabaseNotification::query()->count()), 'a repeat is not news');
    }

    public function test_the_answers_of_a_form_reach_the_analysis_with_their_outcome_and_the_comparison(): void
    {
        foreach ([['0551111111', 'long'], ['0552222222', 'long'], ['0553333333', 'short'], ['0554444444', 'short']] as [$phone, $horizon]) {
            $this->postJson('/api/v1/public/landing/'.$this->link->token.'/submit', [
                'submission_id' => (string) str()->uuid(), 'consent' => true,
                'answers' => $this->answers(['mobile' => $phone, 'horizon' => $horizon]),
                'visitor_id' => 'v_'.str_repeat('a', 20), 'session_id' => 's_'.str_repeat('b', 20),
            ])->assertOk();
        }

        // Two of the "now" answers are qualified and one is sold: the analysis must say the answer "long" is the better one.
        $this->asTenant($this->t['tenant'], function () {
            foreach (Lead::query()->whereIn('phone_normalized', ['+966551111111', '+966552222222'])->get() as $i => $lead) {
                $lead->forceFill(['qualified_at' => now()] + ($i === 0 ? ['status' => 'won'] : []))->save();
            }
        });

        $r = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->formId}/answers")->assertOk()->json('data');
        $this->assertSame(4, $r['totals']['unique']);
        $horizon = collect($r['fields'])->firstWhere('key', 'investment_horizon');
        $this->assertNotNull($horizon, 'the form\'s own question is read as a field, nothing about it is known to the code');
        $this->assertSame(4, $horizon['answered']);
        $long = collect($horizon['answers'])->first(fn ($g) => $g['answer'] === 'أكثر من 7 سنوات');
        $this->assertEquals(100, $long['qualified_rate']);
        $this->assertEquals(50, $long['won_rate']);

        $compare = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/forms/compare?days=30')->assertOk()->json('data.forms');
        $this->assertCount(1, $compare);
        $this->assertSame(4, $compare[0]['unique']);
        $this->assertEquals(50, $compare[0]['qualified_rate']);
        $this->assertEquals(25, $compare[0]['won_rate']);

        $this->actingAs($this->rival['admin'])->getJson('/api/v1/tracking/forms/compare?days=30')->assertOk()->assertJsonPath('data.forms', []);
    }

    public function test_another_workspace_sees_none_of_it(): void
    {
        $this->submit('0551234567')->assertOk();

        $centre = $this->actingAs($this->rival['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        $this->assertSame(0, $centre['counts']['leads']);
        $this->assertSame(0, $centre['unknown']['claimed']);
        $this->assertSame([], $centre['unknown']['sources']);
        $this->actingAs($this->rival['admin'])->getJson('/api/v1/leads')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_a_failure_after_capture_keeps_the_lead_its_link_and_the_submit_event(): void
    {
        $this->mock(FormSignals::class, fn ($m) => $m->shouldReceive('apply')->andThrow(new \RuntimeException('boom')));

        $this->submit('0551234567')->assertOk();

        $lead = $this->asTenant($this->t['tenant'], fn () => Lead::query()->first());
        $this->assertNotNull($lead);
        $this->assertSame($this->link->id, (int) $lead->first_touch_link_id);
        $this->assertSame(1, TrackingEvent::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('event_type', 'form_submit')->count());
    }

    public function test_when_the_lead_cannot_be_made_the_press_stays_on_its_link_as_an_error(): void
    {
        $this->mock(LeadIngestionService::class, fn ($m) => $m->shouldReceive('ingest')->andThrow(new \RuntimeException('boom')));
        $this->withoutExceptionHandling();

        try {
            $this->submit('0551234567');
            $this->fail('the error must reach the caller');
        } catch (\RuntimeException) {
        }

        $this->assertCount(0, $this->asTenant($this->t['tenant'], fn () => Lead::query()->get()));
        $rejected = TrackingEvent::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('event_type', 'form_rejected')->first();
        $this->assertNotNull($rejected);
        $this->assertSame($this->link->id, (int) $rejected->tracking_link_id, 'the failed press is still the link\'s');
        $this->assertSame('error', $rejected->meta['reason'] ?? null);
    }

    public function test_the_same_customer_filling_the_form_again_triggers_the_rules_once_a_day(): void
    {
        Event::fake([LeadSignal::class]);
        $this->submit('0551234567')->assertOk();
        $this->submit('+966 55 123 4567')->assertOk();
        $this->submit('551234567')->assertOk();

        $heard = Event::dispatched(LeadSignal::class, fn ($e) => $e->signal === 'lead.form_submitted');
        $this->assertCount(1, $heard, 'a rule hears the form once a day per customer');
    }
}
