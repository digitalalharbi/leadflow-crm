<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\Reservation;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every number the link analytics shows opens the list it names, with the same count: the funnel's own step conditions are
 * the list's filter, the link is named by its public id, and another workspace's link or lead can never appear in it.
 */
class LinkNumbersOpenTheirListsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private array $rival;

    private Project $project;

    private TrackingLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Lists Co');
        $this->rival = $this->provisionTenant('Rival Lists Co');
        $this->project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'النرجس']));
        $this->link = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create(['token' => 'lst'.random_int(1000000, 9999999), 'name' => 'إعلان', 'channel' => 'meta', 'mode' => 'landing', 'project_id' => $this->project->id]));
    }

    private function lead(array $attributes = [], ?TrackingLink $link = null, $tenant = null): Lead
    {
        $tenant ??= $this->t['tenant'];

        return $this->asTenant($tenant, function () use ($attributes, $link, $tenant) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new', 'project_id' => $tenant->is($this->t['tenant']) ? $this->project->id : null]);
            if (($attributes['status'] ?? 'new') !== 'new') {
                $attributes += ['first_contact_at' => now()->subDay(), 'last_contact_at' => now()->subDay()];
            }
            $lead->forceFill($attributes + ['first_touch_link_id' => $link?->id ?? $this->link->id, 'created_at' => now()->subDay()])->saveQuietly();

            return $lead->fresh();
        });
    }

    private function journey(): void
    {
        $this->lead();
        $this->lead(['qualification_status' => 'qualified', 'status' => 'qualified']);
        $interested = $this->lead(['qualification_status' => 'qualified', 'status' => 'qualified', 'interest_level' => 'hot']);
        $won = $this->lead(['status' => 'won', 'won_at' => now(), 'deal_value_minor' => 100000]);

        $this->asTenant($this->t['tenant'], function () use ($interested, $won) {
            DB::table('appointments')->insert(['uuid' => (string) str()->uuid(), 'tenant_id' => $this->t['tenant']->id, 'lead_id' => $interested->id, 'scheduled_at' => now()->subHours(5), 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
            Reservation::create(['lead_id' => $won->id, 'status' => 'converted']);
            DB::table('appointments')->insert(['uuid' => (string) str()->uuid(), 'tenant_id' => $this->t['tenant']->id, 'lead_id' => $won->id, 'scheduled_at' => now()->subDays(2), 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        });
        // Not claimed by any link: the "unknown" number.
        $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'بلا رابط', 'phone_normalized' => '+9665513'.self::uniqueDigits(5), 'status' => 'new', 'project_id' => $this->project->id]))->forceFill(['created_at' => now()->subDay()])->saveQuietly();
    }

    private function total(array $query): int
    {
        return (int) $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?'.http_build_query($query + ['per_page' => 5]))->assertOk()->json('meta.total');
    }

    public function test_each_number_in_a_links_analytics_opens_a_list_of_exactly_that_many(): void
    {
        $this->journey();
        $data = $this->actingAs($this->t['admin'])->getJson("/api/v1/tracking/links/{$this->link->uuid}/analytics?days=30")->assertOk()->json('data');
        $c = $data['analytics']['counts'];
        $period = ['date_from' => $data['range']['from'], 'date_to' => $data['range']['to'], 'tracking_link' => [$this->link->uuid]];

        $this->assertSame(4, $c['leads']);
        $this->assertSame($c['leads'], $this->total($period));

        foreach (['qualified' => 'qualified', 'interested' => 'interested', 'visits' => 'visit', 'reservations' => 'reservation', 'won' => 'won', 'appointments' => 'booked'] as $count => $step) {
            $this->assertSame($c[$count], $this->total($period + ['funnel' => $step]), "the {$count} number and its list disagree");
        }
    }

    public function test_the_unknown_number_opens_the_leads_no_link_claimed(): void
    {
        $this->journey();
        $centre = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        $period = ['date_from' => $centre['range']['from'], 'date_to' => $centre['range']['to']];

        $this->assertSame(1, $centre['unknown']['leads']);
        $this->assertSame($centre['unknown']['leads'], $this->total($period + ['touched' => '0']));
        $this->assertSame($centre['unknown']['claimed'], $this->total($period + ['touched' => '1']));
        $this->assertSame($centre['counts']['leads'], $this->total($period + ['touch_channel' => 'meta']));
    }

    public function test_another_workspaces_link_opens_nothing_here_and_its_leads_are_never_listed(): void
    {
        $this->journey();
        $rivalLink = $this->asTenant($this->rival['tenant'], fn () => TrackingLink::create(['token' => 'rvl'.random_int(1000000, 9999999), 'name' => 'منافس', 'channel' => 'meta', 'mode' => 'landing']));
        $this->lead([], $rivalLink, $this->rival['tenant']);

        $this->assertSame(0, $this->total(['tracking_link' => [$rivalLink->uuid]]), 'a link of another workspace named a list here');
        // Mixed with ours: only ours counts, and the rival's lead is not in it.
        $this->assertSame(4, $this->total(['tracking_link' => [$rivalLink->uuid, $this->link->uuid]]));
        $this->assertSame(5, $this->total([]), 'five leads of this workspace, none of the rival');
        $this->assertSame(0, $this->total(['tracking_link' => ['not-a-uuid']]), 'a malformed id is an empty list, not an error and not everything');
    }

    private function taps(TrackingLink $link, int $n): void
    {
        $this->asTenant($this->t['tenant'], function () use ($link, $n) {
            for ($i = 0; $i < $n; $i++) {
                TrackingEvent::create(['tracking_link_id' => $link->id, 'event_type' => 'click', 'visitor_id' => 'v_'.str_pad((string) $i, 20, '0'), 'occurred_at' => now()->subDay(), 'project_id' => $this->project->id, 'event_id' => (string) str()->uuid(), 'session_id' => 's_'.str_pad((string) $i, 20, '0')]);
            }
        });
    }

    public function test_the_weakest_link_is_picked_by_the_server_from_every_link_not_the_loaded_page(): void
    {
        $this->taps($this->link, 40);
        foreach (range(1, 4) as $i) {
            $this->lead(['status' => 'new']);
        }
        // The dead link is the OLDEST of 305; the list endpoint shows only the newest 300, the centre must still find it.
        $dead = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create(['token' => 'dead'.random_int(100000, 999999), 'name' => 'رابط ميت', 'channel' => 'snapchat', 'mode' => 'landing', 'project_id' => $this->project->id]));
        $this->taps($dead, 55);
        $this->asTenant($this->t['tenant'], function () {
            foreach (range(1, 304) as $i) {
                TrackingLink::create(['token' => 'fil'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'name' => 'حشو '.$i, 'channel' => 'meta', 'mode' => 'landing', 'project_id' => $this->project->id]);
            }
        });

        $weak = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data.weakest');
        $this->assertSame($dead->uuid, $weak['link']['id']);
        $this->assertSame('no_leads', $weak['link']['reason']);
        $this->assertSame(55, $weak['link']['clicks']);

        // A paused link is never named; a channel filter narrows the judgement.
        $this->asTenant($this->t['tenant'], fn () => $dead->forceFill(['is_active' => false])->save());
        $weak = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data.weakest');
        $this->assertNotSame($dead->uuid, $weak['link']['id'] ?? null);

        // Another workspace sees none of this.
        $this->actingAs($this->rival['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->assertJsonPath('data.weakest.link', null);
    }

    public function test_the_attention_count_and_the_weakest_taps_are_the_cards_own_numbers_over_every_link(): void
    {
        $dead = $this->asTenant($this->t['tenant'], fn () => TrackingLink::create(['token' => 'dd'.random_int(1000000, 9999999), 'name' => 'ميت', 'channel' => 'snapchat', 'mode' => 'landing', 'project_id' => $this->project->id]));
        $this->taps($dead, 30);
        // A WhatsApp tap counts on the card, so it must count in the judgement too (one definition of a tap).
        $this->asTenant($this->t['tenant'], fn () => TrackingEvent::create(['tracking_link_id' => $dead->id, 'event_type' => 'whatsapp_click', 'visitor_id' => 'v_wa00000000000000001', 'occurred_at' => now()->subDay(), 'project_id' => $this->project->id, 'event_id' => (string) str()->uuid(), 'session_id' => 's_wa00000000000000001']));
        $this->asTenant($this->t['tenant'], function () {
            foreach (range(1, 305) as $i) {
                TrackingLink::create(['token' => 'qq'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'name' => 'ساكن '.$i, 'channel' => 'meta', 'mode' => 'landing', 'project_id' => $this->project->id]);
            }
        });

        $centre = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        // 305 quiet live links + the leaky one + the seeded link (quiet): every link counts, not the 300 the list loads.
        $this->assertSame(306, $centre['states']['quiet']);
        $this->assertSame(1, $centre['states']['leaky']);
        $this->assertSame($centre['states']['quiet'] + $centre['states']['leaky'], $centre['states']['attention']);

        $card = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/links/'.$dead->uuid)->assertOk()->json('data.link');
        $this->assertSame($card['stats']['clicks'], $centre['weakest']['link']['clicks']);
        $this->assertSame(31, $centre['weakest']['link']['clicks']);
    }

    public function test_a_link_with_no_campaign_is_never_named_as_the_weakest_campaign(): void
    {
        $this->taps($this->link, 60);   // plenty of taps, no lead, no campaign

        $centre = $this->actingAs($this->t['admin'])->getJson('/api/v1/tracking/centre?days=30')->assertOk()->json('data');
        $this->assertSame($this->link->uuid, $centre['weakest']['link']['id']);
        $this->assertNull($centre['weakest']['campaign']);
    }
}
