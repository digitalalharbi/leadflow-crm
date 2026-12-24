<?php

namespace Tests\Feature;

use App\Domain\Tracking\Forms\FormSchema;
use App\Models\LandingForm;
use App\Models\Project;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sessions, not events: start rate = started ÷ eligible, completion rate = accepted ÷ started, a sample size on everything, no private answers.
 * Tenant isolation: `test_a_rivals_numbers_never_reach_this_workspace`.
 */
class LandingJourneyReportTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private LandingForm $form;

    private TrackingLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Report Co');
        $this->rival = $this->provisionTenant('Rival Report Co');
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع']));
        $this->form = $this->asTenant($this->t['tenant'], fn () => LandingForm::create([
            'project_id' => $project->id, 'name' => 'صفحة', 'status' => 'published', 'consent_required' => false,
            'fields' => app(FormSchema::class)->normalize([['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'required' => true, 'mapping' => 'lead.full_name'], ['key' => 'mobile', 'type' => 'phone', 'label' => 'الجوال', 'required' => true, 'mapping' => 'lead.phone']]),
        ]));
        $this->link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create([
            'token' => 'rprt'.random_int(100000, 999999), 'name' => 'إعلان', 'channel' => 'snapchat', 'mode' => 'landing', 'landing_form_id' => $this->form->id,
            'project_id' => $project->id, 'utm_source' => 'snapchat', 'utm_campaign' => 'dec_a',
        ]));
    }

    private function event(string $type, string $session, array $extra = [], ?TrackingLink $link = null, ?array $tenant = null): void
    {
        $tenant ??= $this->t;
        $this->asTenant($tenant['tenant'], fn () => TrackingEvent::create(['tracking_link_id' => ($link ?? $this->link)->id, 'event_type' => $type, 'occurred_at' => now(),
            'visitor_id' => 'v_'.$session, 'session_id' => 's_'.$session] + $extra + ['device' => 'mobile']));
    }

    private function report(array $query = [])
    {
        return $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->form->uuid}/journey?".http_build_query($query));
    }

    public function test_rates_are_counted_in_sessions_with_their_own_base(): void
    {
        // Ten sessions saw the page; four started; three of those attempted; two were accepted; one was refused on the phone field.
        foreach (range(1, 10) as $i) {
            $this->event('visit', "s{$i}");
        }
        foreach (range(1, 4) as $i) {
            $this->event('form_start', "s{$i}");
            $this->event('form_start', "s{$i}"); // many events, one session
        }
        foreach (range(1, 3) as $i) {
            $this->event('form_submit_attempt', "s{$i}");
        }
        $this->event('form_rejected', 's3', ['meta' => ['reason' => 'validation', 'fields' => ['mobile']]]);
        $this->event('form_validated', 's1');
        $this->event('lead_accepted', 's1');
        $this->event('lead_accepted', 's2');

        $totals = $this->report()->assertOk()->json('data.totals');

        $this->assertSame(10, $totals['eligible_sessions']);
        $this->assertSame(4, $totals['started_sessions']);
        $this->assertEquals(40.0, $totals['start_rate'], 'started sessions ÷ eligible sessions');
        $this->assertEquals(50.0, $totals['completion_rate'], 'accepted sessions ÷ sessions that started');
        $this->assertSame(3, $totals['attempted_sessions']);
        $this->assertSame(2, $totals['accepted_sessions']);
        $this->assertSame(1, $totals['rejected_sessions']);
        $this->assertSame(10, $totals['sample_size']);
        $this->assertTrue($totals['low_sample'], 'ten sessions is too few to lean on, and the answer says so');
    }

    public function test_a_page_nobody_opened_has_no_rates_not_zero_rates(): void
    {
        $totals = $this->report()->assertOk()->json('data.totals');

        $this->assertNull($totals['start_rate']);
        $this->assertNull($totals['completion_rate']);
        $this->assertSame(0, $totals['eligible_sessions']);
    }

    public function test_the_fields_people_stopped_at_are_keys_and_counts_never_answers(): void
    {
        foreach (['a', 'b', 'c'] as $s) {
            $this->event('visit', $s);
            $this->event('form_start', $s);
        }
        $this->event('form_rejected', 'a', ['meta' => ['reason' => 'validation', 'fields' => ['mobile']]]);
        $this->event('form_rejected', 'a', ['meta' => ['reason' => 'validation', 'fields' => ['mobile']]]);
        $this->event('form_rejected', 'b', ['meta' => ['reason' => 'validation', 'fields' => ['mobile', 'name']]]);
        $this->event('form_abandon', 'c', ['meta' => ['field' => 'name', 'step' => '1']]);

        $fields = collect($this->report()->assertOk()->json('data.fields'))->keyBy('field');

        $this->assertSame(2, $fields['mobile']['error_sessions'], 'two sessions, however many times each was refused');
        $this->assertSame('الجوال', $fields['mobile']['label']);
        $this->assertSame(1, $fields['name']['error_sessions']);
        $this->assertSame(1, $fields['name']['left_here_sessions']);
        $this->assertSame(['field', 'label', 'error_sessions', 'left_here_sessions', 'share_of_started'], array_keys($fields['mobile']));
    }

    public function test_groups_carry_their_own_sample_and_a_device_split(): void
    {
        $this->event('visit', 'p1');
        $this->event('visit', 'p2', ['device' => 'desktop']);
        $this->event('visit', 'p3');
        $this->event('form_start', 'p1');
        $this->event('lead_accepted', 'p1');

        $groups = collect($this->report(['by' => 'device'])->assertOk()->json('data.groups'))->keyBy('key');

        $this->assertSame(2, $groups['mobile']['eligible_sessions']);
        $this->assertSame(1, $groups['desktop']['eligible_sessions']);
        $this->assertSame(1, $groups['mobile']['accepted_sessions']);
        $this->assertTrue($groups['mobile']['low_sample']);
        $this->assertSame('dec_a', collect($this->report(['by' => 'campaign'])->json('data.groups'))->first()['key']);
    }

    public function test_the_all_pages_report_groups_by_page_for_the_workspace(): void
    {
        $this->event('visit', 'q1');

        $json = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/forms/journey')->assertOk()->json('data');

        $this->assertSame('page', $json['by']);
        $this->assertSame('صفحة', $json['groups'][0]['label']);
        $this->assertSame(1, $json['pages']);
    }

    public function test_a_rivals_numbers_never_reach_this_workspace(): void
    {
        $rivalProject = $this->asTenant($this->rival['tenant'], fn () => Project::create(['name' => 'منافس']));
        $rivalForm = $this->asTenant($this->rival['tenant'], fn () => LandingForm::create(['project_id' => $rivalProject->id, 'name' => 'نموذج المنافس', 'status' => 'published', 'fields' => app(FormSchema::class)->normalize([['key' => 'name', 'type' => 'text', 'label' => 'الاسم', 'mapping' => 'lead.full_name']])]));
        $rivalLink = $this->asTenant($this->rival['tenant'], fn () => TrackingLink::create(['token' => 'rvl'.random_int(100000, 999999), 'name' => 'x', 'channel' => 'meta', 'mode' => 'landing', 'landing_form_id' => $rivalForm->id, 'project_id' => $rivalProject->id]));
        foreach (range(1, 5) as $i) {
            $this->event('visit', "r{$i}", [], $rivalLink, $this->rival);
        }

        $this->assertSame(0, $this->report()->assertOk()->json('data.totals.eligible_sessions'));
        $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$rivalForm->uuid}/journey")->assertNotFound();
        $all = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/forms/journey')->assertOk();
        $this->assertSame(0, $all->json('data.totals.eligible_sessions'));
        $this->assertStringNotContainsString('المنافس', $all->getContent());
    }
}
