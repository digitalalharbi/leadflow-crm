<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\DataTransferObjects\IngestionResult;
use App\Domain\Automation\AutomationEngine;
use App\Domain\Mail\InboundEmailRecorder;
use App\Enums\IntegrationProvider;
use App\Enums\Role;
use App\Events\LeadCreated;
use App\Models\AdConnection;
use App\Models\Appointment;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\DealEntry;
use App\Models\IntakeEvent;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadMessage;
use App\Models\LeadSourceEvent;
use App\Models\Project;
use App\Models\Property;
use App\Models\ReportShare;
use App\Models\Reservation;
use App\Models\Task;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The whole lead-to-revenue journey in one place, backend only, fake providers and no outside call (spec §7 "المبيعات" and "التقرير").
 *
 *   a platform's native lead event → ONE opportunity (a replay adds none; the same person in another project is a separate one)
 *   → an owner, a first-contact clock and a task → a human contact attempt → the customer's reply → qualification → a visit
 *   → a reservation → a confirmed sale → confirmed cost and revenue → a report whose live link moves and whose frozen copy does not.
 *
 * Roles are the real ones: owner (`admin`), manager, sales and finance. Tenant isolation is
 * `test_another_workspace_can_neither_read_nor_write_any_object_of_the_journey`.
 *
 * Queued listeners (the first-task rule) have run by the time a request is answered on CI; on a laptop on `QUEUE_CONNECTION=null`
 * they have not, so the test hands the engine the very event the pipeline raised — once — and both read the same.
 */
class LeadToRevenueJourneyTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private User $manager;

    private User $sales;

    private User $finance;

    private Project $tower;

    private Project $oasis;

    private Property $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake();

        $this->t = $this->provisionTenant('Journey Co');
        $this->rival = $this->provisionTenant('Rival Journey Co');
        $this->withoutJourney($this->t['tenant']);
        $this->withoutJourney($this->rival['tenant']);

        $this->manager = $this->makeUser($this->t['tenant'], Role::Manager);
        $this->sales = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->finance = $this->makeUser($this->t['tenant'], Role::Finance);

        $this->asTenant($this->t['tenant'], function () {
            TenantSetting::query()->update(['assignment_mode' => 'round_robin']);
            AutomationRule::create(['name' => 'مهمة أول اتصال', 'trigger' => 'lead.created', 'conditions' => [], 'actions' => [['type' => 'create_task', 'title' => 'اتصل بالعميل الجديد', 'in_hours' => 1, 'priority' => 'high']]]);
            $this->tower = Project::create(['name' => 'برج الأفق', 'sales_template' => 'real_estate']);
            $this->oasis = Project::create(['name' => 'واحة النرجس', 'sales_template' => 'real_estate']);
            $this->unit = Property::create(['project_id' => $this->tower->id, 'code' => 'T-12', 'property_type' => 'apartment', 'unit_type' => '3BR', 'price_minor' => 90_000_000]);
        });
    }

    private function as(User $user): static
    {
        // Another actor in the same test: forget the previous one, or the guard answers for them.
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    /** A native lead event, the way a platform delivers it (the provider's own lead id is the identity of the EVENT). */
    private function native(array $data, ?Project $project = null, ?array $tenant = null): IngestionResult
    {
        $tenant ??= $this->t;
        $data = $data + ['full_name' => 'عميل الرحلة', 'platform' => 'meta', 'campaign_name' => 'حملة الأفق', 'campaign_id' => 'cmp-1'];
        if ($project !== null) {
            $data['project_id'] = $project->id;
        }

        return app(LeadIngestionService::class)->ingest($tenant['tenant']->fresh(), IncomingLead::fromArray(IntegrationProvider::Meta, $data));
    }

    /** What the queue would have done on its own. Once, and only if it has not. */
    private function settle(Lead $lead): void
    {
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            if (! AutomationRun::where('lead_id', $lead->id)->where('trigger', 'lead.created')->exists()) {
                app(AutomationEngine::class)->handle(new LeadCreated($lead->fresh()));
            }
        });
    }

    private function report(array $query = []): array
    {
        return $this->as($this->t['admin'])->getJson('/api/v1/reports/real-estate?'.http_build_query($query + ['days' => 30, 'project_id' => $this->tower->uuid]))->assertOk()->json('data.real_estate');
    }

    private function open(string $url): TestResponse
    {
        return $this->getJson('/api/v1/shared/reports/'.basename($url));
    }

    public function test_a_native_lead_event_becomes_one_opportunity_a_replay_adds_none_and_another_project_is_its_own(): void
    {
        $first = $this->native(['phone' => '0551230001', 'provider_lead_id' => 'meta-evt-1'], $this->tower);
        $this->assertTrue($first->wasAccepted());

        // The platform redelivers the event three times (it does, on any slow answer): the same event, seen again.
        foreach (range(1, 3) as $_) {
            $replay = $this->native(['phone' => '0551230001', 'provider_lead_id' => 'meta-evt-1'], $this->tower);
            $this->assertTrue($replay->isDuplicate());
        }
        // The same person under a NEW event id and another spelling of the number: a returning customer, not another opportunity.
        $again = $this->native(['phone' => '+966 55 123 0001', 'provider_lead_id' => 'meta-evt-2'], $this->tower);
        $this->assertTrue($again->isDuplicate());

        $this->asTenant($this->t['tenant'], function () use ($first) {
            $this->assertSame(1, Lead::where('project_id', $this->tower->id)->count());
            $this->assertSame(1, Contact::count());
            $this->assertSame(1, LeadSourceEvent::where('provider_lead_id', 'meta-evt-1')->where('was_duplicate', false)->count());
            $event = IntakeEvent::where('dedupe_key', 'meta|lead_form|meta-evt-1')->sole();
            $this->assertSame(4, $event->seen_count, 'one event, seen four times');
            $this->assertSame($first->lead->id, $event->lead_id);
            $this->assertSame(1, (int) Lead::where('project_id', $this->tower->id)->value('re_engaged_count') > 0 ? 1 : 0, 'the second event id re-engaged, it did not duplicate');
        });

        // The same person asks about another project: ONE person, TWO opportunities, each in its own project.
        $other = $this->native(['phone' => '0551230001', 'provider_lead_id' => 'meta-evt-3', 'campaign_name' => 'حملة النرجس'], $this->oasis);
        $this->assertFalse($other->isDuplicate());

        $this->asTenant($this->t['tenant'], function () use ($first, $other) {
            $this->assertSame(1, Contact::count());
            $this->assertSame(2, Lead::count());
            $this->assertNotSame($first->lead->id, $other->lead->id);
            $this->assertSame($first->lead->fresh()->contact_id, $other->lead->fresh()->contact_id);
            $this->assertSame([$this->tower->id, $this->oasis->id], Lead::orderBy('id')->pluck('project_id')->all());
            $this->assertSame('حملة الأفق', $first->lead->fresh()->campaign_name);
            $this->assertSame('حملة النرجس', $other->lead->fresh()->campaign_name);
        });

        // And the database itself still refuses a second opportunity for one person in one project.
        $this->expectException(QueryException::class);
        $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'x', 'phone_normalized' => '+966551230001', 'project_id' => $this->tower->id]));
    }

    public function test_the_full_journey_from_event_to_confirmed_revenue_with_a_live_report_and_a_frozen_one(): void
    {
        // 1. The event. The workspace's rule gives it to the one person who can take it, and the first-contact clock starts.
        $arrived = $this->native(['phone' => '0551230002', 'provider_lead_id' => 'meta-evt-10'], $this->tower);
        $lead = $arrived->lead->fresh();
        $this->settle($lead);
        $lead = $lead->fresh();
        $this->assertNotNull($lead->assigned_to, 'a new lead has an owner: '.json_encode($lead->only(['unassigned_reason', 'assignment_why'])));
        $this->assertContains($lead->assigned_to, [$this->sales->id, $this->manager->id], 'and the owner is someone who works leads, never finance');
        $owner = User::find($lead->assigned_to);

        $clock = $this->as($owner)->getJson("/api/v1/leads/{$lead->uuid}")->assertOk()->json('data.lead.sla');
        $this->assertNotNull($clock, 'a lead nobody has reached carries a first-contact clock');
        $this->assertFalse($clock['breached']);

        // 2. The first task: one, for the owner.
        $task = Task::withoutGlobalScopes()->where('lead_id', $lead->id)->sole();
        $this->assertSame($lead->assigned_to, $task->assigned_to);

        // 3. Nobody calls for two hours: the same clock says it was missed (and says so on the list too).
        $this->travelTo(now()->addHours(2));
        $this->assertTrue($this->as($owner)->getJson("/api/v1/leads/{$lead->uuid}")->json('data.lead.sla.breached'));
        $this->travelBack();

        // 4. A human contact attempt that gets no answer is an attempt, not a contact; a real call is the first contact and stops the clock.
        $this->as($owner)->postJson('/api/v1/work/outcome', ['lead_id' => $lead->uuid, 'outcome' => 'no_answer'])->assertOk();
        // The attempt is on the record with its outcome (whatever it does to the stage is the work queue's own rule).
        $this->assertSame(1, LeadActivity::withoutGlobalScopes()->where('lead_id', $lead->id)->where('meta->attempt_outcome', 'no_answer')->count());
        $this->as($owner)->postJson("/api/v1/leads/{$lead->uuid}/contact", ['channel' => 'call'])->assertOk();
        $this->assertNotNull($lead->fresh()->first_contact_at);
        $this->assertNull($this->as($owner)->getJson("/api/v1/leads/{$lead->uuid}")->json('data.lead.sla'), 'reached: the clock is gone');

        // 5. The customer replies by email; the provider delivers the same message twice (it does): one reply.
        $this->asTenant($this->t['tenant'], function () use ($lead) {
            $recorder = app(InboundEmailRecorder::class);
            $this->assertSame('recorded', $recorder->record($lead->fresh(), 'imap', '<reply-1@example.test>', 'Re: العرض', 'أنا مهتم بالشقة'));
            $this->assertSame('duplicate', $recorder->record($lead->fresh(), 'imap', '<reply-1@example.test>', 'Re: العرض', 'أنا مهتم بالشقة'));
        });
        $this->assertSame(1, LeadMessage::withoutGlobalScopes()->where('lead_id', $lead->id)->where('direction', 'inbound')->count());
        $this->assertNotNull($lead->fresh()->first_response_at);

        // 6. Qualification, by the rules on the answers the rep recorded.
        $this->as($owner)->patchJson("/api/v1/leads/{$lead->uuid}/qualification", ['purchase_timeline' => 'within_month', 'financing_status' => 'approved', 'budget_max' => 950000, 'transaction_type' => 'buy'])->assertOk();
        $this->assertContains($this->as($owner)->getJson("/api/v1/leads/{$lead->uuid}/opportunity")->json('data.opportunity.priority.level'), ['high', 'medium'], 'the answers moved the priority off the floor');
        $this->assertSame('within_month', $lead->fresh()->purchase_timeline);

        // The report so far: a lead, no visit, no money — and money is null (absent), never a zero that looks like a result.
        $before = $this->report();
        $this->assertSame(1, $before['funnel']['leads']);
        $this->assertSame(0, $before['funnel']['visit']);
        $this->assertNull($before['money']['revenue']);

        // 7. A live link and a frozen copy of the report, taken NOW (before the visit, the reservation and the sale).
        $live = $this->as($this->manager)->postJson('/api/v1/report-shares', ['preset' => 'real_estate', 'name' => 'تقرير المالك', 'project_id' => $this->tower->uuid])->assertCreated()->json('data.share');
        $frozen = $this->as($this->manager)->postJson("/api/v1/report-shares/{$live['id']}/snapshot")->assertCreated()->json('data.share');
        $frozenAtStart = $this->open($frozen['url'])->assertOk()->json('data');
        $liveAtStart = $this->open($live['url'])->assertOk()->json('data');

        // 8. The visit: booked is counted, done is counted only when it is done.
        $visit = $this->as($owner)->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'property_id' => $this->unit->uuid])->assertCreated()->json('data.appointment.id');
        $this->assertSame(1, $this->report()['funnel']['appointment']);
        $this->assertSame(0, $this->report()['funnel']['visit']);
        $this->as($owner)->postJson("/api/v1/appointments/{$visit}/transition", ['to' => 'completed'])->assertOk();
        $this->as($owner)->postJson("/api/v1/appointments/{$visit}/outcome", ['outcome' => 'interested'])->assertOk();
        $this->assertSame(1, $this->report()['funnel']['visit']);

        // 9. The reservation holds the unit and is a promise, not revenue; the same unit cannot be held for a second customer.
        $reservation = $this->as($owner)->postJson('/api/v1/reservations', ['lead_id' => $lead->uuid, 'property_id' => $this->unit->uuid, 'amount' => 5000])->assertCreated()->json('data.reservation.id');
        $held = $this->report();
        $this->assertSame(1, $held['funnel']['reservation']);
        $this->assertNull($held['money']['revenue']);
        $rival = $this->native(['phone' => '0551230003', 'provider_lead_id' => 'meta-evt-11'], $this->tower)->lead->fresh();
        $this->as($this->manager)->postJson('/api/v1/reservations', ['lead_id' => $rival->uuid, 'property_id' => $this->unit->uuid])->assertStatus(422);

        // 10. Confirmed, then sold at the typed figure. Only now is there revenue.
        $this->as($owner)->postJson("/api/v1/reservations/{$reservation}/confirm")->assertOk();
        $this->assertNull($this->report()['money']['revenue'], 'a confirmed booking is still not revenue');
        $this->as($owner)->postJson("/api/v1/reservations/{$reservation}/convert", ['deal_value' => 850000])->assertOk();
        $this->assertSame('won', $lead->fresh()->status->value);

        // 11. Cost: confirmed by the manager. A rep and finance (read-only by design) cannot write a figure; a future day is not a cost.
        $this->as($this->sales)->postJson("/api/v1/projects/{$this->tower->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->toDateString()])->assertForbidden();
        $this->as($this->finance)->postJson("/api/v1/projects/{$this->tower->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->toDateString()])->assertForbidden();
        $this->as($this->manager)->postJson("/api/v1/projects/{$this->tower->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->addDays(2)->toDateString()])->assertStatus(422);
        $this->as($this->manager)->postJson("/api/v1/projects/{$this->tower->uuid}/cost-entries", ['amount' => 20000, 'occurred_on' => now()->toDateString(), 'label' => 'إعلانات الأفق'])->assertCreated();

        // The sale is in the funnel at its agreed figure, but no one has CONFIRMED the money yet: the confirmed figure is absent, not a zero.
        $sold = $this->report();
        $this->assertSame(1, $sold['funnel']['won']);
        $this->assertEquals(850000.0, (float) $sold['money']['revenue']);
        $this->assertNull($sold['confirmed']['revenue']['total']);
        $this->as($this->manager)->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 850000])->assertCreated();

        $after = $this->report();
        $this->assertSame(1, $after['funnel']['won']);
        $this->assertEquals(850000.0, (float) $after['confirmed']['revenue']['total']);
        $this->assertEquals(20000.0, (float) $after['confirmed']['cost']['total']);
        // One sale reached the end: the cost of that sale is the whole confirmed cost, not a guess.
        $this->assertEquals(20000.0, (float) $after['confirmed']['cost']['per']['sale']);
        $this->assertSame(1, DealEntry::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('kind', 'revenue')->count());

        // Finance reads the numbers, and only reads them.
        $this->as($this->finance)->getJson('/api/v1/reports/real-estate?days=30')->assertOk();
        $this->as($this->finance)->postJson("/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 1])->assertForbidden();

        // 12. The live link moved; the frozen copy did not, byte for byte. (Workspace branding is read live in both and is not a figure.)
        $liveNow = $this->open($live['url'])->assertOk()->json('data');
        $frozenNow = $this->open($frozen['url'])->assertOk()->json('data');
        $this->assertNotSame($this->figures($liveAtStart), $this->figures($liveNow), 'the live link follows the sale');
        $this->assertSame($this->figures($frozenAtStart), $this->figures($frozenNow), 'the frozen copy is what it was');
        $this->assertSame(0, (int) ($frozenNow['real_estate']['funnel']['won'] ?? $frozenNow['kpis']['won'] ?? 0));
        $this->assertSame(1, (int) ($liveNow['real_estate']['funnel']['won'] ?? $liveNow['kpis']['won'] ?? 0));
    }

    /** What a shared report says, without the parts that are the workspace's identity. */
    private function figures(array $payload): array
    {
        unset($payload['workspace'], $payload['generated_at'], $payload['snapshot']);

        return $payload;
    }

    public function test_each_role_does_only_what_its_role_allows_on_the_same_lead(): void
    {
        $lead = $this->native(['phone' => '0551230004', 'provider_lead_id' => 'meta-evt-20'], $this->tower)->lead->fresh();
        $this->asTenant($this->t['tenant'], fn () => $lead->forceFill(['assigned_to' => $this->sales->id, 'status' => 'won', 'won_at' => now(), 'first_contact_at' => now()])->saveQuietly());
        $otherRep = $this->makeUser($this->t['tenant'], Role::Sales);

        // [method, uri, body, expected status by role]
        $matrix = [
            ['getJson', "/api/v1/leads/{$lead->uuid}", [], ['owner' => 200, 'manager' => 200, 'sales' => 200, 'other_sales' => 403, 'finance' => 200]],
            ['postJson', "/api/v1/leads/{$lead->uuid}/assign", ['assigned_to' => $this->sales->uuid], ['owner' => 200, 'manager' => 200, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['postJson', "/api/v1/projects/{$this->tower->uuid}/cost-entries", ['amount' => 5, 'occurred_on' => now()->toDateString()], ['owner' => 201, 'manager' => 201, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['getJson', '/api/v1/reports/real-estate', [], ['owner' => 200, 'manager' => 200, 'sales' => 403, 'other_sales' => 403, 'finance' => 200]],
            ['postJson', '/api/v1/report-shares', ['preset' => 'real_estate', 'name' => 'r'], ['owner' => 201, 'manager' => 201, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['getJson', '/api/v1/report-shares', [], ['owner' => 200, 'manager' => 200, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['getJson', '/api/v1/leads/export', [], ['owner' => 200, 'manager' => 200, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['getJson', '/api/v1/integrations', [], ['owner' => 200, 'manager' => 403, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['getJson', '/api/v1/webhook-subscriptions', [], ['owner' => 200, 'manager' => 403, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
            ['getJson', '/api/v1/users', [], ['owner' => 200, 'manager' => 200, 'sales' => 403, 'other_sales' => 403, 'finance' => 403]],
        ];
        $actors = ['owner' => $this->t['admin'], 'manager' => $this->manager, 'sales' => $this->sales, 'other_sales' => $otherRep, 'finance' => $this->finance];

        $wrong = [];
        foreach ($matrix as [$method, $uri, $body, $expected]) {
            foreach ($actors as $role => $user) {
                $status = $this->as($user)->{$method}($uri, $body)->baseResponse->getStatusCode();
                if ($status !== $expected[$role]) {
                    $wrong[] = "$role $method $uri => $status (expected {$expected[$role]})";
                }
            }
        }
        $this->assertSame([], $wrong, "the role matrix drifted:\n".implode("\n", $wrong));

        // A rep's own list holds only their own leads; the manager's holds the workspace's.
        $mine = collect($this->as($otherRep)->getJson('/api/v1/leads?per_page=50')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($lead->uuid, $mine);
        $theirs = collect($this->as($this->sales)->getJson('/api/v1/leads?per_page=50')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($lead->uuid, $theirs);
    }

    public function test_another_workspace_can_neither_read_nor_write_any_object_of_the_journey(): void
    {
        // A's journey, up to a sold unit, a confirmed cost and a live and a frozen report.
        $lead = $this->native(['phone' => '0551230005', 'provider_lead_id' => 'meta-evt-30'], $this->tower)->lead->fresh();
        $visit = $this->as($this->t['admin'])->postJson('/api/v1/appointments', ['lead_id' => $lead->uuid, 'scheduled_at' => now()->addDay()->toIso8601String(), 'property_id' => $this->unit->uuid])->assertCreated()->json('data.appointment.id');
        $reservation = $this->as($this->t['admin'])->postJson('/api/v1/reservations', ['lead_id' => $lead->uuid, 'property_id' => $this->unit->uuid, 'amount' => 5000])->assertCreated()->json('data.reservation.id');
        $share = $this->as($this->t['admin'])->postJson('/api/v1/report-shares', ['preset' => 'real_estate', 'name' => 'تقرير', 'project_id' => $this->tower->uuid])->assertCreated()->json('data.share');
        $snapshot = $this->as($this->t['admin'])->postJson("/api/v1/report-shares/{$share['id']}/snapshot")->assertCreated()->json('data.share');
        $state = $this->snapshotOfA();

        $b = $this->rival['admin'];

        // READ: every object by its exact id answers not-found, never forbidden (which would admit it exists).
        foreach (["/api/v1/leads/{$lead->uuid}", "/api/v1/leads/{$lead->uuid}/timeline", "/api/v1/leads/{$lead->uuid}/opportunity", "/api/v1/leads/{$lead->uuid}/deal-steps",
            "/api/v1/projects/{$this->tower->uuid}/cost-entries", "/api/v1/report-shares/{$share['id']}/preview", "/api/v1/report-shares/{$snapshot['id']}/preview",
            "/api/v1/report-shares/{$share['id']}/export", "/api/v1/report-shares/{$share['id']}/analytics"] as $uri) {
            $this->as($b)->getJson($uri)->assertNotFound();
        }

        // WRITE: the same, and nothing of A's changed.
        $writes = [
            ['patchJson', "/api/v1/leads/{$lead->uuid}", ['full_name' => 'مخترق']],
            ['postJson', "/api/v1/leads/{$lead->uuid}/assign", ['assigned_to' => $b->uuid]],
            ['postJson', "/api/v1/leads/{$lead->uuid}/status", ['status' => 'contacted']],
            ['postJson', "/api/v1/leads/{$lead->uuid}/contact", ['channel' => 'call']],
            ['postJson', "/api/v1/leads/{$lead->uuid}/revenue-entry", ['amount' => 1]],
            ['patchJson', "/api/v1/leads/{$lead->uuid}/qualification", ['purchase_timeline' => 'within_month']],
            ['postJson', "/api/v1/reservations/{$reservation}/convert", ['deal_value' => 1]],
            ['postJson', "/api/v1/reservations/{$reservation}/cancel", ['reason' => 'x']],
            ['postJson', "/api/v1/appointments/{$visit}/transition", ['to' => 'cancelled']],
            ['postJson', "/api/v1/projects/{$this->tower->uuid}/cost-entries", ['amount' => 1, 'occurred_on' => now()->toDateString()]],
            ['postJson', "/api/v1/report-shares/{$share['id']}/snapshot", []],
            ['postJson', "/api/v1/report-shares/{$share['id']}/pause", []],
            ['postJson', "/api/v1/report-shares/{$share['id']}/regenerate", []],
            ['postJson', "/api/v1/report-shares/{$share['id']}/duplicate", []],
            ['postJson', "/api/v1/report-shares/{$share['id']}/revoke", []],
            ['patchJson', "/api/v1/report-shares/{$snapshot['id']}", ['name' => 'مخترق']],
            ['deleteJson', "/api/v1/report-shares/{$share['id']}", []],
        ];
        foreach ($writes as [$method, $uri, $body]) {
            $this->as($b)->{$method}($uri, $body)->assertNotFound();
        }
        $this->assertSame($state, $this->snapshotOfA(), 'nothing of A changed under B\'s attempts');

        // The report of the rival, and its list of links and its export, hold none of A's.
        $this->assertSame(0, $this->as($b)->getJson('/api/v1/reports/real-estate?days=30')->assertOk()->json('data.real_estate.funnel.leads'));
        $this->assertSame([], $this->as($b)->getJson('/api/v1/report-shares')->assertOk()->json('data.shares') ?? []);
        $this->assertSame([], collect($this->as($b)->getJson('/api/v1/leads?per_page=50')->assertOk()->json('data'))->pluck('id')->all());
        $csv = $this->as($b)->get('/api/v1/leads/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('0551230005', $csv);
        $this->assertStringNotContainsString('966551230005', $csv);

        // The public share: A's own token opens A's report; a token B makes opens only B's; a guessed token is not found; a revoked one is gone.
        $this->open($share['url'])->assertOk();
        $own = $this->as($b)->postJson('/api/v1/report-shares', ['preset' => 'real_estate', 'name' => 'تقرير الخصم'])->assertCreated()->json('data.share');
        $this->assertSame(0, (int) $this->open($own['url'])->assertOk()->json('data.real_estate.funnel.leads'));
        $this->getJson('/api/v1/shared/reports/'.str_repeat('a', 40))->assertNotFound();

        // The platform's own intake: B's page id / key cannot place a lead in A; a lead sent to A's endpoint naming B's project lands nowhere in B.
        $endpoint = $this->asTenant($this->t['tenant'], fn () => WebhookEndpoint::first());
        $endpoint->forceFill(['secret_hash' => Hash::make('journey-secret-0123456789')])->saveQuietly();
        $rivalProject = $this->asTenant($this->rival['tenant'], fn () => Project::create(['name' => 'مشروع الخصم']));
        $this->withHeader('X-Webhook-Secret', 'journey-secret-0123456789')->postJson("/api/v1/integrations/webhooks/{$endpoint->key}/leads", [
            'name' => 'عميل الويب هوك', 'mobile' => '0551230006', 'project_id' => $rivalProject->id, 'tenant_id' => $this->rival['tenant']->id,
        ])->assertOk();
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $this->rival['tenant']->id)->count(), 'a payload cannot choose another workspace or its project');
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->where('phone_normalized', '+966551230006')->count());
        $this->assertNotSame($rivalProject->id, Lead::withoutGlobalScopes()->where('phone_normalized', '+966551230006')->value('project_id'));
        // B's key with A's secret, and A's key with no secret: refused, and nothing is written.
        $rivalEndpoint = $this->asTenant($this->rival['tenant'], fn () => WebhookEndpoint::first());
        $this->withHeader('X-Webhook-Secret', 'journey-secret-0123456789')->postJson("/api/v1/integrations/webhooks/{$rivalEndpoint->key}/leads", ['mobile' => '0551230007'])->assertStatus(401);
        $this->flushHeaders()->postJson("/api/v1/integrations/webhooks/{$endpoint->key}/leads", ['mobile' => '0551230008'])->assertStatus(401);
        $this->assertSame(0, Lead::withoutGlobalScopes()->whereIn('phone_normalized', ['+966551230007', '+966551230008'])->count());
    }

    /** A fingerprint of everything A owns that a stranger could try to change. */
    private function snapshotOfA(): array
    {
        return $this->asTenant($this->t['tenant'], fn () => [
            Lead::orderBy('id')->get(['id', 'full_name', 'status', 'assigned_to', 'deal_value_minor'])->toArray(),
            Reservation::orderBy('id')->get(['id', 'status'])->toArray(),
            Appointment::orderBy('id')->get(['id', 'status'])->toArray(),
            DealEntry::count(),
            ReportShare::orderBy('id')->get(['id', 'name', 'paused_at', 'revoked_at', 'archived_at'])->toArray(),
        ]);
    }

    public function test_an_ad_connection_callback_believes_only_its_own_unused_sealed_state(): void
    {
        config(['integrations.meta.app_id' => '123', 'integrations.meta.app_secret' => 'oauth-test-secret']);
        $mint = fn (array $over = []) => Crypt::encryptString(json_encode($over + [
            'p' => 'ads:meta', 'tenant' => $this->t['tenant']->id, 'user' => $this->t['admin']->id, 'issued' => now()->timestamp, 'nonce' => str()->random(24),
        ]));
        $callback = fn (string $platform, string $state) => $this->get("/api/v1/oauth/ads/{$platform}/callback?code=abc&state=".urlencode($state));
        $connections = fn () => AdConnection::withoutGlobalScopes()->count() + Integration::withoutGlobalScopes()->where('provider', '!=', 'webhook')->count();
        $baseline = $connections();

        // A guessed value, a state for another platform, an expired one, and a body that was never sealed by this server: all "invalid_state".
        foreach ([
            'guess' => 'not-a-state',
            'plain json' => json_encode(['p' => 'ads:meta', 'tenant' => $this->rival['tenant']->id, 'user' => $this->rival['admin']->id, 'issued' => now()->timestamp, 'nonce' => 'n']),
            'other platform' => $mint(['p' => 'ads:tiktok']),
            'expired' => $mint(['issued' => now()->subDay()->timestamp]),
        ] as $label => $state) {
            $this->assertStringContainsString('ads=invalid_state', (string) $callback('meta', $state)->assertRedirect()->headers->get('Location'), $label);
        }

        // A user who is not in that workspace (a tenant id from one place, a user id from another) is no one.
        $mixed = $mint(['tenant' => $this->t['tenant']->id, 'user' => $this->rival['admin']->id]);
        $this->assertStringContainsString('ads=invalid_state', (string) $callback('meta', $mixed)->assertRedirect()->headers->get('Location'));

        // A genuine state works once: the platform refuses the code (faked), and the second use is a replay.
        Http::fake(['*' => Http::response(['error' => 'bad'], 400)]);
        $good = $mint();
        $this->assertStringNotContainsString('invalid_state', (string) $callback('meta', $good)->assertRedirect()->headers->get('Location'));
        $this->assertStringContainsString('ads=invalid_state', (string) $callback('meta', $good)->assertRedirect()->headers->get('Location'));

        $this->assertSame($baseline, $connections(), 'no connection was made for anyone by any of it');
        Mail::assertNothingSent();
    }

    public function test_no_response_of_the_journey_carries_a_secret(): void
    {
        $marker = 'JOURNEY-SECRET-MARK-9F3A';
        $this->asTenant($this->t['tenant'], function () use ($marker) {
            Integration::create(['provider' => 'meta', 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
                'credentials' => ['access_token' => $marker.'-token', 'client_secret' => $marker.'-client', 'page_tokens' => ['111' => $marker.'-page']], 'config' => ['page_ids' => ['111']]]);
        });
        $lead = $this->native(['phone' => '0551230009', 'provider_lead_id' => 'meta-evt-40'], $this->tower)->lead->fresh();
        $share = $this->as($this->t['admin'])->postJson('/api/v1/report-shares', ['preset' => 'real_estate', 'name' => 'محمي', 'password' => $marker.'-pass', 'project_id' => $this->tower->uuid])->assertCreated()->json('data.share');
        $this->as($this->t['admin'])->postJson("/api/v1/report-shares/{$share['id']}/snapshot")->assertCreated();

        $uris = ['/api/v1/integrations', '/api/v1/ad-connections', '/api/v1/leads?per_page=50', "/api/v1/leads/{$lead->uuid}", "/api/v1/leads/{$lead->uuid}/timeline", "/api/v1/leads/{$lead->uuid}/journey",
            '/api/v1/report-shares', "/api/v1/report-shares/{$share['id']}/preview", '/api/v1/webhook-logs', '/api/v1/webhook-subscriptions', '/api/v1/users', '/api/v1/auth/me', '/api/v1/settings'];
        foreach ($uris as $uri) {
            $response = $this->as($this->t['admin'])->getJson($uri);
            $this->assertLessThan(500, $response->baseResponse->getStatusCode(), $uri);
            $this->assertStringNotContainsString($marker, (string) $response->getContent(), "$uri leaked a secret");
            $this->assertStringNotContainsString('secret_hash', (string) $response->getContent(), "$uri leaked a hash");
            $this->assertStringNotContainsString('"password"', (string) $response->getContent(), "$uri leaked a password field");
        }
        // The shared page of a locked report says "locked" and nothing about the numbers or the password.
        $locked = $this->open($share['url'])->assertStatus(401);
        $this->assertStringNotContainsString($marker, (string) $locked->getContent());
        $this->assertArrayNotHasKey('kpis', $locked->json('data') ?? []);

        // At rest: the password is hashed, the frozen payload and the credentials are encrypted.
        $raw = DB::table('report_shares')->get();
        $this->assertStringNotContainsString($marker, json_encode($raw));
        $this->assertStringNotContainsString($marker, (string) DB::table('integrations')->where('provider', 'meta')->value('credentials'));
        $this->assertStringNotContainsString($marker, (string) DB::table('audit_logs')->pluck('changes')->implode(' '));
    }

    public function test_sign_in_and_the_public_door_are_rate_limited(): void
    {
        RateLimiter::clear('');
        $statuses = [];
        foreach (range(1, 8) as $_) {
            $statuses[] = $this->postJson('/api/v1/auth/login', ['email' => $this->t['admin']->email, 'password' => 'wrong-password'])->baseResponse->getStatusCode();
        }
        $this->assertContains(429, $statuses, 'a wrong password cannot be tried forever');
        $this->assertNotSame(429, $statuses[0], 'the first answers are refusals, not locks');

        config(['integrations.webhooks.rate_limit_per_minute' => 3]);
        $endpoint = $this->asTenant($this->t['tenant'], fn () => WebhookEndpoint::first());
        $endpoint->forceFill(['secret_hash' => Hash::make('journey-secret-0123456789')])->saveQuietly();
        $codes = [];
        foreach (range(1, 6) as $i) {
            $codes[] = $this->withHeader('X-Webhook-Secret', 'journey-secret-0123456789')->postJson("/api/v1/integrations/webhooks/{$endpoint->key}/leads", ['mobile' => '05512300'.(10 + $i)])->baseResponse->getStatusCode();
        }
        $this->assertContains(429, $codes, 'an ad platform that hammers the door is slowed');
        $this->assertSame(3, Lead::withoutGlobalScopes()->where('tenant_id', $this->t['tenant']->id)->count(), 'and what was refused was not written');
    }
}
