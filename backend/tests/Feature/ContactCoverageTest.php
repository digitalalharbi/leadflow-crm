<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Contact coverage (lane F, spec §7): what the manager reads about how leads were worked.
 *
 * Protects: the spec's worked example (100 in, 30 tried, 20 reached); that an automatic message is never an
 * attempt; that a tap is an attempt and not a reach; that a customer writing back after a person tried is a
 * reach; that each rate names its whole; and that another workspace never leaks into the numbers.
 */
class ContactCoverageTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-25 10:00:00');
        $this->t = $this->provisionTenant('Coverage Co');
        $this->withoutJourney($this->t['tenant']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function leads(int $n, array $as = [], $tenant = null): array
    {
        $tenant ??= $this->t['tenant'];

        return $this->asTenant($tenant, function () use ($n, $as) {
            $made = [];
            for ($i = 0; $i < $n; $i++) {
                $made[] = Lead::create([
                    'full_name' => 'عميل '.$i,
                    'phone_normalized' => '+9665001'.self::uniqueDigits(5),
                    'status' => 'new',
                    'assigned_to' => ($as['assigned_to'] ?? $this->t['admin']->id),
                ])->fresh();
            }

            return $made;
        });
    }

    private function log(Lead $lead, ActivityType $type, ?User $actor, array $meta = []): void
    {
        $this->asTenant($this->t['tenant'], fn () => app(ActivityLogger::class)->log($lead, $type, $actor, null, $meta));
    }

    private function board(array $query = []): array
    {
        return $this->actingAs($this->t['admin'])->getJson('/api/v1/reports/contact-coverage?'.http_build_query($query))->assertOk()->json('data');
    }

    public function test_the_worked_example_100_leads_30_tried_20_reached(): void
    {
        $leads = $this->leads(100);
        $rep = $this->t['admin'];

        foreach (array_slice($leads, 0, 20) as $lead) {
            $this->log($lead, ActivityType::Contacted, $rep);          // reached
        }
        foreach (array_slice($leads, 20, 10) as $lead) {
            $this->log($lead, ActivityType::NoAnswer, $rep);           // tried, not reached
        }

        $m = $this->board()['metrics'];

        $this->assertSame(100, $this->board()['eligible']);
        $this->assertEquals(30.0, $m['attempt_coverage']['value']);
        $this->assertSame(30, $m['attempt_coverage']['numerator']);
        $this->assertSame(100, $m['attempt_coverage']['denominator']);
        $this->assertEquals(20.0, $m['successful_contact']['value']);
        $this->assertSame(100, $m['successful_contact']['denominator']);
        $this->assertSame(70, $m['without_attempt']['count']);
        // Reached of those tried is its own question, with its own whole.
        $this->assertEquals(66.7, $m['reached_of_attempted']['value']);
        $this->assertSame(30, $m['reached_of_attempted']['denominator']);
    }

    public function test_an_automatic_message_is_never_an_attempt_and_a_tap_is_not_a_reach(): void
    {
        [$auto, $tap, $replied] = $this->leads(3);
        $rep = $this->t['admin'];

        // No actor: a rule. Even marked as reached it must count for nothing.
        $this->log($auto, ActivityType::WhatsappSent, null, ['attempt_outcome' => 'reached']);
        $this->log($tap, ActivityType::WhatsappClicked, $rep);
        $this->log($replied, ActivityType::Called, $rep);
        $this->log($replied, ActivityType::WhatsappReceived, null);

        $this->assertNull($auto->fresh()->first_attempt_at);
        $this->assertNotNull($tap->fresh()->first_attempt_at);
        $this->assertNull($tap->fresh()->first_reached_at);
        // The customer wrote back after a person tried: reached, by the customer's own act.
        $this->assertNotNull($replied->fresh()->first_reached_at);

        $m = $this->board()['metrics'];
        $this->assertSame(2, $m['attempt_coverage']['numerator']);
        $this->assertSame(1, $m['successful_contact']['numerator']);
        $this->assertSame(1, $m['without_attempt']['count']);
    }

    public function test_a_customer_writing_first_is_not_a_reach_until_a_person_has_tried(): void
    {
        [$lead] = $this->leads(1);

        $this->log($lead, ActivityType::WhatsappReceived, null);

        $this->assertNull($lead->fresh()->first_reached_at);
    }

    public function test_the_first_attempt_moment_never_moves_and_speed_is_median_and_p90(): void
    {
        $leads = $this->leads(3);
        $rep = $this->t['admin'];

        foreach ([10, 20, 100] as $i => $minutes) {
            Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00')->addMinutes($minutes));
            Lead::withoutGlobalScopes()->whereKey($leads[$i]->id)->update(['created_at' => '2026-12-25 10:00:00']);
            $this->log($leads[$i], ActivityType::Called, $rep);
            // A second, later attempt must not move the first.
            Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00')->addMinutes($minutes + 500));
            $this->log($leads[$i], ActivityType::Called, $rep);
        }
        Carbon::setTestNow('2026-12-26 10:00:00');

        $speed = $this->board(['days' => 5])['metrics']['first_attempt_minutes'];

        $this->assertSame(3, $speed['sample']);
        $this->assertEquals(20.0, $speed['median']);
        $this->assertEquals(84.0, $speed['p90']);
    }

    public function test_nothing_to_measure_is_a_dash_with_a_reason_and_never_zero(): void
    {
        $m = $this->board()['metrics'];

        $this->assertNull($m['attempt_coverage']['value']);
        $this->assertSame('no_eligible_leads', $m['attempt_coverage']['reason']);
        $this->assertNull($m['first_attempt_minutes']['median']);
        $this->assertNull($m['follow_up_compliance']['value']);

        // A real zero is a zero: leads arrived and nobody tried.
        $this->leads(4);
        $m = $this->board()['metrics'];
        $this->assertEquals(0.0, $m['attempt_coverage']['value']);
        $this->assertNull($m['attempt_coverage']['reason']);
        $this->assertNull($m['first_attempt_minutes']['median']);
    }

    public function test_a_rep_sees_only_their_own_leads_and_cannot_ask_about_a_colleague(): void
    {
        $rep = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $mine = $this->leads(2, ['assigned_to' => $rep->id]);
        $this->leads(5);
        $this->log($mine[0], ActivityType::Contacted, $rep);

        $data = $this->actingAs($rep)->getJson('/api/v1/reports/contact-coverage?owner='.$this->t['admin']->uuid)->assertOk()->json('data');

        $this->assertSame(2, $data['eligible']);
        $this->assertSame('own', $data['scope']['kind']);
        $this->assertNull($data['scope']['owner']);
        $this->assertSame(1, $data['metrics']['successful_contact']['numerator']);
    }

    public function test_another_workspace_never_appears_in_the_numbers_and_an_unknown_owner_is_an_empty_scope(): void
    {
        $other = $this->provisionTenant('Other Co');
        $this->withoutJourney($other['tenant']);
        $foreign = $this->asTenant($other['tenant'], function () use ($other) {
            return Lead::create(['full_name' => 'غريب', 'phone_normalized' => '+9665009'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $other['admin']->id])->fresh();
        });
        $this->asTenant($other['tenant'], fn () => app(ActivityLogger::class)->log($foreign, ActivityType::Contacted, $other['admin']));

        $mine = $this->leads(3);

        $data = $this->board();
        $this->assertSame(3, $data['eligible']);
        $this->assertSame(0, $data['metrics']['successful_contact']['numerator']);

        // An owner id from the other workspace is not a colleague here: nothing, not everything.
        $empty = $this->board(['owner' => $other['admin']->uuid]);
        $this->assertSame(0, $empty['eligible']);
        $this->assertNull($empty['scope']['owner']);

        $this->assertSame(0, LeadActivity::withoutGlobalScopes()->where('lead_id', $mine[0]->id)->whereNotNull('attempt_outcome')->count());
    }

    public function test_by_owner_rows_carry_their_own_whole(): void
    {
        $other = $this->asTenant($this->t['tenant'], fn () => $this->makeUser($this->t['tenant'], Role::Sales));
        $a = $this->leads(4);
        $b = $this->leads(2, ['assigned_to' => $other->id]);
        $this->log($a[0], ActivityType::Contacted, $this->t['admin']);
        $this->log($b[0], ActivityType::NoAnswer, $other);

        $rows = collect($this->board()['by_owner']);
        $mine = $rows->firstWhere('owner.id', $this->t['admin']->uuid);
        $theirs = $rows->firstWhere('owner.id', $other->uuid);

        $this->assertSame(4, $mine['leads']);
        $this->assertEquals(25.0, $mine['reached']['value']);
        $this->assertSame(2, $theirs['leads']);
        $this->assertEquals(50.0, $theirs['attempted']['value']);
        $this->assertEquals(0.0, $theirs['reached']['value']);
    }

    public function test_the_listed_counter_rules_open_the_same_rows_as_the_numbers(): void
    {
        $leads = $this->leads(5);
        $this->log($leads[0], ActivityType::Contacted, $this->t['admin']);
        $this->log($leads[1], ActivityType::NoAnswer, $this->t['admin']);

        $count = fn (string $key) => $this->asTenant($this->t['tenant'], fn () => Lead::query()->inView($key)->count());

        $this->assertSame(2, $count('attempted'));
        $this->assertSame(1, $count('reached'));
        $this->assertSame(3, $count('unattempted'));
    }

    public function test_the_leads_list_opens_the_rows_behind_each_number(): void
    {
        $leads = $this->leads(5);
        $this->log($leads[0], ActivityType::Contacted, $this->t['admin']);
        $this->log($leads[1], ActivityType::NoAnswer, $this->t['admin']);

        foreach (['attempted' => 2, 'reached' => 1, 'unattempted' => 3] as $contact => $expected) {
            $rows = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads?contact={$contact}&per_page=50")->assertOk()->json('data');
            $this->assertCount($expected, $rows, $contact);
        }
    }

    public function test_communication_quality_reply_rate_speed_and_unanswered_open_the_leads_they_count(): void
    {
        // Nothing written to yet: a dash with its reason, never a zero.
        $this->leads(2);
        $m = $this->board()['metrics'];
        $this->assertNull($m['reply_rate']['value']);
        $this->assertSame('no_contacted_leads', $m['reply_rate']['reason']);
        $this->assertNull($m['first_reply_minutes']['median']);

        // Four were written to: one answered in 30 minutes, one answered after the window, two are still waiting.
        [$fast, $slow, $wait1, $wait2] = $this->leads(4);
        $at = Carbon::now()->subDays(10);
        foreach ([$fast, $slow, $wait1, $wait2] as $lead) {
            $lead->forceFill(['first_contact_at' => $at])->saveQuietly();
        }
        $fast->forceFill(['first_response_at' => $at->copy()->addMinutes(30)])->saveQuietly();
        $slow->forceFill(['first_response_at' => $at->copy()->addDays(8)])->saveQuietly();

        $m = $this->board()['metrics'];
        $this->assertSame(1, $m['reply_rate']['numerator']);
        $this->assertSame(4, $m['reply_rate']['denominator']);
        $this->assertSame(7, $m['reply_rate']['window_days']);
        $this->assertEquals(30.0, $m['first_reply_minutes']['median']);
        $this->assertSame(2, $m['unanswered']['count']);

        // Each number opens exactly the rows it counts.
        foreach (['cohort_replied' => 1, 'cohort_unanswered' => 2, 'cohort_contacted' => 4] as $contact => $expected) {
            $rows = $this->actingAs($this->t['admin'])->getJson("/api/v1/leads?contact={$contact}&per_page=50")->assertOk()->json('data');
            $this->assertCount($expected, $rows, $contact);
        }

        // Another workspace's conversations never enter this workspace's rate.
        $other = $this->provisionTenant('Other Co');
        $theirs = $this->leads(3, [], $other['tenant']);
        foreach ($theirs as $lead) {
            $lead->forceFill(['first_contact_at' => $at, 'first_response_at' => $at->copy()->addMinute()])->saveQuietly();
        }
        $this->assertSame(4, $this->board()['metrics']['reply_rate']['denominator']);
    }
}
