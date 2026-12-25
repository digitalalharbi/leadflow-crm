<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Attribution\AttributionLedger;
use App\Domain\Leads\LeadCounters;
use App\Domain\Tracking\EventType;
use App\Enums\IntegrationProvider;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Attribution is a history of evidence: verified only on a platform's own word, inferred on a link or a claim, and
 * unattributed with a reason when there is nothing. A guess never becomes a fact and a past answer is never overwritten.
 */
class LeadAttributionTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();

        // Listeners are not under test, and a queued listener's event cannot be rebuilt on PHP 8.3 (CI runs 8.4).
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class]);
        $this->a = $this->provisionTenant('Attr A');
        $this->b = $this->provisionTenant('Attr B');
    }

    private function arrive(array $t, array $data, IntegrationProvider $provider = IntegrationProvider::GenericWebhook, array $raw = []): Lead
    {
        return app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray($provider, $data, $raw))->lead;
    }

    private function current(array $t, Lead $lead): ?LeadAttribution
    {
        return $this->asTenant($t['tenant'], fn () => LeadAttribution::where('lead_id', $lead->id)->where('is_current', true)->first());
    }

    private function link(array $t, array $attrs = []): TrackingLink
    {
        return $this->asTenant($t['tenant'], fn () => TrackingLink::create($attrs + ['token' => 'at'.random_int(100000, 999999), 'name' => 'رابط', 'channel' => 'snapchat']));
    }

    public function test_a_platforms_own_delivery_is_verified_and_a_utm_claim_never_is(): void
    {
        $meta = $this->arrive($this->a, ['phone' => '0551000001', 'provider_lead_id' => 'm1', 'campaign_id' => 'c-77', 'platform' => 'meta'], IntegrationProvider::Meta);
        $claim = $this->arrive($this->a, ['phone' => '0551000002', 'utm_source' => 'meta', 'utm_campaign' => 'eid', 'platform' => 'meta']);

        $this->assertSame('verified', $this->current($this->a, $meta)->status);
        $this->assertSame('provider_ids', $this->current($this->a, $meta)->basis);
        $this->assertSame('c-77', $this->current($this->a, $meta)->campaign_key);

        $c = $this->current($this->a, $claim);
        $this->assertSame('inferred', $c->status);
        $this->assertSame('utm_claim', $c->basis);
        $this->assertSame('not_platform_delivery', $c->reason);
    }

    public function test_nothing_documented_is_unattributed_with_the_reason_never_a_guess(): void
    {
        $none = $this->arrive($this->a, ['phone' => '0551000003']);
        $paid = $this->arrive($this->a, ['phone' => '0551000004', 'platform' => 'snapchat']);
        $manual = $this->arrive($this->a, ['phone' => '0551000005'], IntegrationProvider::Manual);

        $this->assertSame(['unattributed', 'no_touch'], [$this->current($this->a, $none)->status, $this->current($this->a, $none)->reason]);
        $this->assertSame('paid_platform_missing_ids', $this->current($this->a, $paid)->reason);
        $this->assertSame('manual_entry', $this->current($this->a, $manual)->reason);
    }

    public function test_the_first_documented_touch_and_the_last_eligible_touch_are_kept_apart(): void
    {
        $link = $this->link($this->a);
        $lead = $this->arrive($this->a, ['phone' => '0551000006', 'provider_lead_id' => 'm2', 'campaign_id' => 'c-1', 'platform' => 'meta'], IntegrationProvider::Meta);

        // The person clicked a Snapchat link 5 days before the form.
        $this->asTenant($this->a['tenant'], function () use ($lead, $link) {
            TrackingEvent::create(['event_type' => EventType::Click->value, 'lead_id' => $lead->id, 'tracking_link_id' => $link->id, 'occurred_at' => now()->subDays(5)]);
        });
        $row = $this->asTenant($this->a['tenant'], fn () => app(AttributionLedger::class)->refresh($lead));

        $this->assertSame('verified', $row->status);
        $this->assertSame('link', $row->first_touch['level']);
        $this->assertSame('snapchat', $row->first_touch['channel']);
        $this->assertSame('provider', $row->credited_touch['level']);
        $this->assertSame('meta', $row->credited_touch['channel']);
        $this->assertSame(2, $row->version);
    }

    public function test_a_touch_outside_the_window_is_history_not_credit(): void
    {
        $link = $this->link($this->a);
        $lead = $this->arrive($this->a, ['phone' => '0551000007']);
        $this->asTenant($this->a['tenant'], function () use ($lead, $link) {
            TrackingEvent::create(['event_type' => EventType::Click->value, 'lead_id' => $lead->id, 'tracking_link_id' => $link->id, 'occurred_at' => now()->subDays(45)]);
        });
        $row = $this->asTenant($this->a['tenant'], fn () => app(AttributionLedger::class)->refresh($lead));

        $this->assertSame('unattributed', $row->status);
        $this->assertSame('outside_window', $row->reason);
        $this->assertFalse($row->first_touch['in_window']);
        $this->assertSame(30, $row->window_days);

        // A longer stated window credits it, as an inferred (link) answer.
        $wide = $this->asTenant($this->a['tenant'], fn () => app(AttributionLedger::class)->refresh($lead, windowDays: 60));
        $this->assertSame(['inferred', 'link'], [$wide->status, $wide->basis]);
    }

    public function test_history_is_appended_never_overwritten_and_an_unchanged_answer_adds_nothing(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '0551000008']);
        $ledger = app(AttributionLedger::class);

        $same = $this->asTenant($this->a['tenant'], fn () => $ledger->refresh($lead));
        $this->assertSame(1, $same->version);

        $link = $this->link($this->a);
        $this->asTenant($this->a['tenant'], fn () => TrackingEvent::create(['event_type' => EventType::Click->value, 'lead_id' => $lead->id, 'tracking_link_id' => $link->id, 'occurred_at' => now()->subHour()]));
        $next = $this->asTenant($this->a['tenant'], fn () => $ledger->refresh($lead));

        $this->assertSame(2, $next->version);
        $all = $this->asTenant($this->a['tenant'], fn () => LeadAttribution::where('lead_id', $lead->id)->orderBy('version')->get());
        $this->assertSame(['unattributed', 'inferred'], $all->pluck('status')->all());
        $this->assertSame([false, true], $all->pluck('is_current')->all());
        $this->assertNotNull($all[0]->superseded_at);
        $this->assertSame('no_touch', $all[0]->reason, 'the earlier answer is exactly as it was');
    }

    public function test_coverage_is_evidenced_over_eligible_and_the_card_equals_its_list(): void
    {
        $this->arrive($this->a, ['phone' => '0552000001', 'provider_lead_id' => 'k1', 'campaign_id' => 'c', 'platform' => 'meta'], IntegrationProvider::Meta);
        $this->arrive($this->a, ['phone' => '0552000002', 'utm_source' => 'x']);
        $this->arrive($this->a, ['phone' => '0552000003']);
        $this->arrive($this->a, ['phone' => '0552000004'], IntegrationProvider::Manual);   // never eligible

        $this->asTenant($this->a['tenant'], function () {
            $cov = LeadCounters::attributionCoverage(Lead::query());
            $this->assertSame(['eligible' => 3, 'evidenced' => 2, 'verified' => 1, 'inferred' => 1, 'unattributed' => 1], array_diff_key($cov, ['percent' => 1]));
            $this->assertSame(66.7, $cov['percent']);

            $tally = LeadCounters::tally(Lead::query(), ['attribution_eligible', 'attribution_evidenced', 'attribution_unattributed']);
            foreach (['attribution_eligible', 'attribution_evidenced', 'attribution_unattributed'] as $key) {
                $this->assertSame($tally[$key], LeadCounters::apply(Lead::query()->reorder(), $key)->count(), $key);
            }
        });

        $this->asTenant($this->b['tenant'], function () {
            $this->assertNull(LeadCounters::attributionCoverage(Lead::query())['percent'], 'no eligible leads is a dash, not zero');
        });
    }

    public function test_the_coverage_endpoint_groups_by_channel_and_names_why_the_rest_is_not_attributed(): void
    {
        $this->arrive($this->a, ['phone' => '0553000001', 'provider_lead_id' => 'e1', 'campaign_id' => 'camp-9', 'platform' => 'meta'], IntegrationProvider::Meta);
        $this->arrive($this->a, ['phone' => '0553000002', 'platform' => 'snapchat']);

        Sanctum::actingAs($this->a['admin']);
        $r = $this->getJson('/api/v1/tracking/attribution/coverage?days=30')->assertOk();

        $r->assertJsonPath('data.total.eligible', 2)->assertJsonPath('data.total.evidenced', 1)->assertJsonPath('data.total.percent', 50)
            ->assertJsonPath('data.window_days', 30)->assertJsonPath('data.campaigns.0.campaign', 'camp-9')
            ->assertJsonPath('data.reasons.0.reason', 'paid_platform_missing_ids')->assertJsonPath('data.not_evaluated', 0);
    }

    public function test_the_coverage_endpoint_counts_opportunities_and_wins_of_the_accepted_leads_in_one_workspace_only(): void
    {
        $won = $this->arrive($this->a, ['phone' => '0553100001', 'platform' => 'meta']);
        $this->arrive($this->a, ['phone' => '0553100002', 'platform' => 'meta']);
        $this->asTenant($this->a['tenant'], fn () => Lead::query()->whereKey($won->id)->update(['status' => 'won', 'first_contact_at' => now()]));

        Sanctum::actingAs($this->a['admin']);
        $this->getJson('/api/v1/tracking/attribution/coverage')->assertOk()
            ->assertJsonPath('data.stages.opportunity', 1)->assertJsonPath('data.stages.won', 1);

        Sanctum::actingAs($this->b['admin']);
        $this->getJson('/api/v1/tracking/attribution/coverage')->assertOk()
            ->assertJsonPath('data.stages.opportunity', 0)->assertJsonPath('data.stages.won', 0);
    }

    public function test_a_lead_shows_its_versions_and_touches_and_another_workspace_cannot_open_them(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '0554000001', 'provider_lead_id' => 'z1', 'campaign_id' => 'c', 'platform' => 'meta'], IntegrationProvider::Meta);

        Sanctum::actingAs($this->a['admin']);
        $this->getJson("/api/v1/leads/{$lead->uuid}/attribution")->assertOk()
            ->assertJsonPath('data.current.status', 'verified')->assertJsonPath('data.versions.0.version', 1)
            ->assertJsonPath('data.touches.0.level', 'provider');

        Sanctum::actingAs($this->b['admin']);
        $this->getJson("/api/v1/leads/{$lead->uuid}/attribution")->assertNotFound();
        $this->getJson('/api/v1/tracking/attribution/coverage')->assertOk()->assertJsonPath('data.total.eligible', 0)->assertJsonPath('data.campaigns', []);
        $this->assertSame(0, $this->asTenant($this->b['tenant'], fn () => LeadAttribution::count()));
    }

    public function test_the_backfill_previews_first_applies_by_run_and_rolls_back(): void
    {
        $lead = $this->arrive($this->a, ['phone' => '0555000001', 'utm_source' => 'meta']);
        $this->asTenant($this->a['tenant'], fn () => LeadAttribution::query()->delete());   // a lead from before the ledger

        $this->artisan('leadflow:attribution-evaluate', ['--tenant' => $this->a['tenant']->slug])->assertSuccessful();
        $this->assertNull($this->current($this->a, $lead), 'a preview writes nothing');

        $this->artisan('leadflow:attribution-evaluate', ['--tenant' => $this->a['tenant']->slug, '--apply' => true])->assertSuccessful();
        $row = $this->current($this->a, $lead);
        $this->assertSame(['inferred', 'backfill'], [$row->status, $row->computed_by]);
        $this->assertNotNull($row->run_id);

        $this->artisan('leadflow:attribution-evaluate', ['--tenant' => $this->a['tenant']->slug, '--rollback' => $row->run_id])->assertSuccessful();
        $this->assertNull($this->current($this->a, $lead));
    }
}
