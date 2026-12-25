<?php

namespace Tests\Feature;

use App\Domain\Automation\Thresholds;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * «الأخطر الآن» is worked out on the server over every lead the person may see: a first contact past its deadline, then
 * the oldest broken promise, then hot and flagged leads. Its total is the number the late list opens.
 */
class MyDayRiskTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-27 07:00:00');
        $this->t = $this->provisionTenant('Risk Co');
        $this->withoutJourney($this->t['tenant']);
        $this->rep = $this->makeUser($this->t['tenant']);
        $this->t['tenant']->settings->forceFill([
            'timezone' => 'Asia/Riyadh', 'first_contact_target_minutes' => 60,
            'work_days' => [7, 1, 2, 3, 4], 'work_starts_at' => '09:00', 'work_ends_at' => '18:00',
        ])->save();
        Thresholds::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead($tenant, ?User $owner, array $columns = [], string $createdUtc = '2026-12-20 08:00:00', string $name = 'عميل'): Lead
    {
        $lead = $this->asTenant($tenant, function () use ($owner, $createdUtc, $name) {
            $lead = Lead::create(['full_name' => $name, 'phone_normalized' => '+9665003'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $owner?->id]);
            $lead->forceFill(['created_at' => Carbon::parse($createdUtc, 'UTC')])->saveQuietly();

            return $lead;
        });

        if ($columns !== []) {
            DB::table('leads')->where('id', $lead->id)->update($columns);
        }

        return $lead->fresh();
    }

    /** A contacted lead whose promised call passed `$days` days ago. */
    private function promised($tenant, ?User $owner, int $days, array $more = []): Lead
    {
        return $this->lead($tenant, $owner, $more + ['status' => 'contacted', 'first_contact_at' => now()->subDays(60), 'next_follow_up_at' => now()->subDays($days)]);
    }

    // The database clock decides "overdue" (now()), so promises here are days old, never hours, to stay clear of the faked test time.
    private function risk(User $as, string $query = ''): array
    {
        return $this->actingAs($as)->getJson('/api/v1/my-day/risk'.$query)->assertOk()->json('data');
    }

    public function test_the_worst_customer_is_found_among_sixteen_hundred_not_just_the_first_page(): void
    {
        $seed = $this->promised($this->t['tenant'], $this->rep, 3);
        $row = (array) DB::table('leads')->where('id', $seed->id)->first();

        $batch = [];
        for ($i = 0; $i < 1600; $i++) {
            $copy = $row;
            unset($copy['id']);
            $copy['uuid'] = (string) Str::uuid();
            $copy['phone_normalized'] = '+96655'.str_pad((string) (100000 + $i), 7, '0', STR_PAD_LEFT);
            $batch[] = $copy;
            if (count($batch) === 400) {
                DB::table('leads')->insert($batch);
                $batch = [];
            }
        }

        // Created last, so a screen that read the first page would never see them.
        $oldest = $this->promised($this->t['tenant'], $this->rep, 40, ['temperature' => 'hot', 'is_priority' => true]);
        $missed = $this->lead($this->t['tenant'], $this->rep, [], '2026-12-24 06:00:00');

        $data = $this->risk($this->rep->refresh(), '?limit=3');

        $this->assertSame([$missed->uuid, $oldest->uuid], array_slice(collect($data['items'])->pluck('id')->all(), 0, 2));
        $this->assertTrue($data['items'][0]['breached']);
        $this->assertSame(1603, $data['total']);
        $this->assertSame(1, $data['breached']);
        $this->assertCount(3, $data['items']);

        // The count is the list it opens.
        $list = $this->actingAs($this->rep)->getJson('/api/v1/leads?late=1&per_page=1')->assertOk();
        $this->assertSame($data['total'], $list->json('meta.total'));
    }

    public function test_hot_then_flagged_break_a_tie_between_equal_promises(): void
    {
        $due = now()->subDays(5);
        $plain = $this->promised($this->t['tenant'], $this->rep, 5, ['next_follow_up_at' => $due]);
        $flagged = $this->promised($this->t['tenant'], $this->rep, 5, ['next_follow_up_at' => $due, 'is_priority' => true]);
        $hot = $this->promised($this->t['tenant'], $this->rep, 5, ['next_follow_up_at' => $due, 'temperature' => 'hot']);

        $this->assertSame([$hot->uuid, $flagged->uuid, $plain->uuid], collect($this->risk($this->rep)['items'])->pluck('id')->all());
    }

    public function test_a_rep_reads_only_their_own_and_a_manager_reads_the_workspace(): void
    {
        $colleague = $this->makeUser($this->t['tenant']);
        $mine = $this->promised($this->t['tenant'], $this->rep, 3);
        $theirs = $this->promised($this->t['tenant'], $colleague, 9);
        $nobodys = $this->promised($this->t['tenant'], null, 6);

        $rep = $this->risk($this->rep);
        $this->assertSame([$mine->uuid], collect($rep['items'])->pluck('id')->all());
        $this->assertSame(1, $rep['total']);

        $manager = $this->risk($this->t['admin']);
        $this->assertSame([$theirs->uuid, $nobodys->uuid, $mine->uuid], collect($manager['items'])->pluck('id')->all());
        $this->assertSame(3, $manager['total']);

        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?late=1&per_page=1')->assertOk();
        $this->assertSame($manager['total'], $list->json('meta.total'));
    }

    public function test_another_workspace_never_appears_in_the_ranking_or_the_total(): void
    {
        $mine = $this->promised($this->t['tenant'], $this->rep, 2);
        $other = $this->provisionTenant('Other Risk Co');
        $this->withoutJourney($other['tenant']);
        $otherRep = $this->makeUser($other['tenant']);
        $theirs = $this->promised($other['tenant'], $otherRep, 90, ['temperature' => 'hot']);

        $data = $this->risk($this->t['admin']);
        $this->assertSame([$mine->uuid], collect($data['items'])->pluck('id')->all());
        $this->assertSame(1, $data['total']);
        $this->assertNotContains($theirs->uuid, collect($data['items'])->pluck('id')->all());
    }

    public function test_legacy_leads_without_temperature_promise_or_name_are_ranked_without_error(): void
    {
        $missed = $this->lead($this->t['tenant'], $this->rep, ['full_name' => ''], '2026-12-24 06:00:00');
        $old = $this->promised($this->t['tenant'], $this->rep, 200, ['temperature' => 'cold']);

        $data = $this->risk($this->rep);
        $this->assertSame([$missed->uuid, $old->uuid], collect($data['items'])->pluck('id')->all());
        $this->assertNull($data['items'][0]['due_at']);
        $this->assertSame(2, $data['total']);
    }

    public function test_a_closed_lead_with_a_pending_promise_is_not_at_risk(): void
    {
        $this->promised($this->t['tenant'], $this->rep, 10, ['status' => 'lost']);
        $this->promised($this->t['tenant'], $this->rep, 10, ['status' => 'won']);

        $this->assertSame(['items' => [], 'total' => 0], collect($this->risk($this->rep))->only(['items', 'total'])->all());
    }
}
