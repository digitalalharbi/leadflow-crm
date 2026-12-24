<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationEngine;
use App\Domain\Tracking\Forms\FormTemplates;
use App\Events\LeadCreated;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadSourceEvent;
use App\Models\Project;
use App\Models\Task;
use App\Models\TenantSetting;
use App\Models\TrackingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The end-to-end acceptance of a landing page, in one place (Lead-to-Revenue §6 and §13), with fake data and no outside call:
 *
 *   a page is made and published → a campaign link is made for it → a visitor on a phone opens it → presses the button → presses it AGAIN
 *   (same submission) → the same customer fills it on another device → and the same customer comes from a form on the customer's own website
 *
 * and then, for all of that, ONE customer / opportunity in the right project, from the right campaign, with the right employee, one task
 * and one automation trace, an event per press that is told apart from the person, and a report that says so — nothing doubled.
 *
 * Tenant isolation: `test_another_workspace_sees_none_of_it_and_the_same_submission_id_there_is_its_own_lead`.
 *
 * The automation listener is queued. With a real queue (CI) it has run by the time the press is answered; where the queue is not
 * run (a laptop on `QUEUE_CONNECTION=null`) the test hands the engine the very event the pipeline raised — once — so both read the same.
 */
class LandingToRevenueAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0551230099';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private array $t;

    private array $rival;

    private $sales;

    private Project $project;

    private array $form;

    private array $link;

    protected function setUp(): void
    {
        parent::setUp();
        // Nothing here may reach a real customer: mail and HTTP are fakes, and the journey's own messages are not part of this proof.
        Mail::fake();
        Http::fake();

        $this->t = $this->provisionTenant('Accept Co');
        $this->rival = $this->provisionTenant('Rival Accept Co');
        $this->sales = $this->makeUser($this->t['tenant']);
        $this->withoutJourney($this->t['tenant']);
        $this->withoutJourney($this->rival['tenant']);

        $this->asTenant($this->t['tenant'], function () {
            TenantSetting::query()->update(['assignment_mode' => 'round_robin']);
            AutomationRule::create(['name' => 'مهمة أول اتصال', 'trigger' => 'lead.created', 'conditions' => [], 'actions' => [['type' => 'create_task', 'title' => 'اتصل بالعميل الجديد', 'in_hours' => 1, 'priority' => 'high']]]);
        });

        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'مشروع اختبار القبول']));
        $this->form = $this->makePage($this->t, $this->project, 'accept-page-1');
        $this->link = $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->form['id']}/links", [
            'name' => 'سناب ديسمبر', 'channel' => 'snapchat', 'utm_source' => 'snapchat', 'utm_medium' => 'paid_social', 'utm_campaign' => 'accept_dec',
        ])->assertCreated()->json('data.link');
    }

    /** @return array<string,mixed> */
    private function makePage(array $tenant, Project $project, string $slug): array
    {
        $form = $this->actingAs($tenant['admin'])->postJson('/api/v1/tracking/forms', ['name' => 'صفحة القبول', 'project_id' => $project->uuid, 'slug' => $slug, 'page' => ['template' => 'service_offer']] + FormTemplates::get('service_lead'))->assertCreated()->json('data.form');
        $this->actingAs($tenant['admin'])->postJson("/api/v1/tracking/forms/{$form['id']}/publish")->assertOk();

        return $form;
    }

    /** A visitor opens the page on a phone and gets the visit's session. */
    private function open(string $token, string $visitor, array $query = []): string
    {
        return $this->withHeader('User-Agent', self::IPHONE)->getJson("/api/v1/public/landing/{$token}?".http_build_query(['mt_vid' => $visitor] + $query))->assertOk()->json('data.tracking.session_id');
    }

    private function press(string $token, string $submission, string $visitor, string $session, string $phone = self::PHONE)
    {
        return $this->withHeader('User-Agent', self::IPHONE)->postJson("/api/v1/public/landing/{$token}/submit", [
            'submission_id' => $submission, 'consent' => true, 'visitor_id' => $visitor, 'session_id' => $session,
            'answers' => ['name' => 'عميل القبول', 'mobile' => $phone],
        ]);
    }

    /** What the queue would have done on its own. Once, and only if it has not. */
    private function settle(Lead $lead): void
    {
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            if (! AutomationRun::where('lead_id', $lead->id)->where('trigger', 'lead.created')->exists()) {
                app(AutomationEngine::class)->handle(new LeadCreated($lead));
            }
        });
    }

    private function events(string $type, ?int $tenantId = null)
    {
        return TrackingEvent::withoutGlobalScopes()->where('tenant_id', $tenantId ?? $this->t['tenant']->id)->where('event_type', $type);
    }

    public function test_a_page_a_campaign_link_a_press_and_a_replay_become_one_customer_with_everything_attached(): void
    {
        $visitor = 'v_'.str_repeat('a', 20);
        $session = $this->open($this->link['token'], $visitor, ['sccid' => 'snap-click-1']);
        $first = (string) str()->uuid();

        $this->press($this->link['token'], $first, $visitor, $session)->assertOk()->assertJsonPath('data.duplicate', false);
        // The same press again (a double tap, a dropped connection): the same submission, answered, not repeated.
        $this->press($this->link['token'], $first, $visitor, $session)->assertOk()->assertJsonPath('data.duplicate', true);

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->sole();
        $this->settle($lead);
        $lead = $lead->fresh();

        // The opportunity: one, in the page's project, from the campaign the link names, on the platform the link is for.
        $this->assertSame($this->project->id, $lead->project_id);
        $this->assertSame('snapchat', $lead->platform);
        $this->assertSame('accept_dec', $lead->utm_campaign);
        $this->assertSame('mobile', $lead->device);
        // The employee: round robin gave it to the one person who can take it.
        $this->assertSame($this->sales->id, $lead->assigned_to);

        // The identifier: the press is the source event's id, once — a replay did not add a second.
        $this->assertSame(1, LeadSourceEvent::withoutGlobalScopes()->where('lead_id', $lead->id)->where('provider_lead_id', $first)->count());

        // The events: one visit, one submit, one accepted, and the replay told apart as a duplicate — never a second lead_accepted.
        $this->assertSame(1, $this->events('visit')->count());
        $this->assertSame(1, $this->events('form_submit')->count());
        $this->assertSame(1, $this->events('lead_accepted')->count());
        $this->assertSame(1, $this->events('form_duplicate')->count());
        $accepted = $this->events('lead_accepted')->sole();
        $this->assertSame($lead->id, $accepted->lead_id);
        $this->assertSame('accept_dec', $accepted->utm_campaign);
        $this->assertSame($session, $accepted->session_id);

        // The task and the automation trace: one each, on that lead, for that employee.
        $task = Task::withoutGlobalScopes()->where('lead_id', $lead->id)->sole();
        $this->assertSame($this->sales->id, $task->assigned_to);
        $this->assertSame(1, AutomationRun::withoutGlobalScopes()->where('lead_id', $lead->id)->where('trigger', 'lead.created')->where('outcome', 'applied')->count());

        // Nothing went out to the customer: the proof is made without sending.
        $this->assertSame(0, LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->where('direction', 'outbound')->count());
        Mail::assertNothingSent();
        Http::assertNothingSent();

        // The report says the same: one session pressed and was accepted, one person, a replay on the side.
        $report = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->form['id']}/journey")->assertOk()->json('data');
        $this->assertSame(1, $report['totals']['accepted_sessions']);
        $this->assertSame(1, $report['totals']['unique_leads']);
        $this->assertSame(1, $report['totals']['duplicate_sessions']);
        $this->assertSame('accept_dec', $report['groups'][0]['key']);
    }

    public function test_the_same_customer_on_another_device_and_from_the_customers_own_site_is_still_one_opportunity_and_one_task(): void
    {
        $one = 'v_'.str_repeat('a', 20);
        $two = 'v_'.str_repeat('b', 20);

        $sessionOne = $this->open($this->link['token'], $one);
        $this->press($this->link['token'], (string) str()->uuid(), $one, $sessionOne)->assertOk();
        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->sole();
        $this->settle($lead);

        // Another device, the number written another way: a returning customer, not a new one.
        $sessionTwo = $this->open($this->link['token'], $two);
        $this->press($this->link['token'], (string) str()->uuid(), $two, $sessionTwo, '+966 55 123 0099')->assertOk()->assertJsonPath('data.duplicate', false);

        // And from a form on the customer's own website, through a key scoped to this page.
        $key = $this->actingAs($this->t['admin'])->postJson("/api/v1/tracking/forms/{$this->form['id']}/keys", ['name' => 'موقع العميل', 'origins' => ['https://www.example-clinic.sa']])->assertCreated();
        $this->postJson('/api/v1/public/external/'.$key->json('data.public_key').'/submit', [
            'submission_id' => (string) str()->uuid(), 'consent' => true, 'answers' => ['name' => 'عميل القبول', 'mobile' => '966551230099'],
        ], ['Origin' => 'https://www.example-clinic.sa'])->assertOk();

        // Three presses that were accepted, and one person.
        $this->assertSame(3, $this->events('form_submit')->count());
        $this->assertSame(3, $this->events('lead_accepted')->count());
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->count());
        $this->assertSame(1, Task::withoutGlobalScopes()->where('lead_id', $lead->id)->count());
        $this->assertSame(1, AutomationRun::withoutGlobalScopes()->where('lead_id', $lead->id)->where('trigger', 'lead.created')->count());
        $this->assertSame(1, $this->events('lead_accepted')->get()->filter(fn ($e) => $e->meta['duplicate_customer'] === false)->count(), 'only the first press made a customer');
        $this->assertNotNull($this->events('form_submit')->get()->first(fn ($e) => ($e->meta['external_key'] ?? null) !== null), 'the press from the customer’s own site is told apart');

        // The report separates the presses from the person: more accepted presses than people.
        $report = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->form['id']}/journey?by=day")->assertOk()->json('data');
        $this->assertSame(1, $report['totals']['unique_leads']);
        $this->assertGreaterThanOrEqual(2, $report['totals']['accepted_sessions']);
    }

    public function test_another_workspace_sees_none_of_it_and_the_same_submission_id_there_is_its_own_lead(): void
    {
        $visitor = 'v_'.str_repeat('a', 20);
        $session = $this->open($this->link['token'], $visitor);
        $submission = (string) str()->uuid();
        $this->press($this->link['token'], $submission, $visitor, $session)->assertOk();

        // Nothing of it is in the rival's workspace, and its screens cannot reach this one's page.
        $rivalId = $this->rival['tenant']->id;
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $rivalId)->count());
        $this->assertSame(0, TrackingEvent::withoutGlobalScopes()->where('tenant_id', $rivalId)->count());
        $this->assertSame(0, Task::withoutGlobalScopes()->where('tenant_id', $rivalId)->count());
        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->form['id']}/journey")->assertNotFound();
        $this->actingAs($this->rival['admin'])->getJson("/api/v1/tracking/forms/{$this->form['id']}/keys")->assertNotFound();

        // The rival's own page takes the very same submission id and the very same number as ITS OWN customer: a submission id is never global.
        $rivalProject = $this->asTenant($this->rival['tenant'], fn () => Project::create(['name' => 'مشروع الخصم']));
        $rivalForm = $this->makePage($this->rival, $rivalProject, 'rival-accept-page');
        $rivalLink = $this->actingAs($this->rival['admin'])->postJson("/api/v1/tracking/forms/{$rivalForm['id']}/links", ['name' => 'رابط الخصم', 'channel' => 'snapchat', 'utm_campaign' => 'rival_campaign'])->assertCreated()->json('data.link');
        $rivalSession = $this->open($rivalLink['token'], 'v_'.str_repeat('c', 20));

        $this->press($rivalLink['token'], $submission, 'v_'.str_repeat('c', 20), $rivalSession)->assertOk()->assertJsonPath('data.duplicate', false);

        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $rivalId)->count());
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->count());
        $this->assertSame('rival_campaign', Lead::withoutGlobalScopes()->where('tenant_id', $rivalId)->value('utm_campaign'));
        $this->assertSame('accept_dec', Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->value('utm_campaign'));

        // This workspace's report counts its own customer only.
        $report = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/forms/{$this->form['id']}/journey")->assertOk()->json('data');
        $this->assertSame(1, $report['totals']['unique_leads']);
    }
}
