<?php

namespace Tests\Feature;

use App\Domain\Automation\Thresholds;
use App\Domain\Sla\FirstContactDeadline;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * «Late» is one number (lane journey, spec §5): the team board, «يومي» and the leads list a team number opens all read
 * the lead's OWN first-contact deadline (workspace, project, source and priority targets, counted in working minutes).
 * The old flat "older than the workspace target in wall-clock minutes" no longer decides it anywhere in this path.
 */
class LateIsOneDefinitionTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();
        // Sunday 10:00 in Riyadh: a working day, nine to six.
        Carbon::setTestNow('2026-12-27 07:00:00');
        $this->t = $this->provisionTenant('Late Co');
        $this->withoutJourney($this->t['tenant']);
        $this->rep = $this->makeUser($this->t['tenant']);
        $this->t['tenant']->settings->forceFill([
            'timezone' => 'Asia/Riyadh', 'first_contact_target_minutes' => 60,
            'work_days' => [7, 1, 2, 3, 4], 'work_starts_at' => '09:00', 'work_ends_at' => '18:00',
            'sla_rules' => ['by_source' => ['meta' => 15], 'priority_minutes' => null],
        ])->save();
        Thresholds::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(string $createdUtc, array $attributes = [], ?User $owner = null, $tenant = null): Lead
    {
        $tenant ??= $this->t['tenant'];
        $owner ??= $this->rep;

        return $this->asTenant($tenant, function () use ($createdUtc, $attributes, $owner) {
            $lead = Lead::create($attributes + ['full_name' => 'L'.random_int(100, 999), 'phone_normalized' => '+9665002'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $owner->id]);
            $lead->forceFill(['created_at' => Carbon::parse($createdUtc, 'UTC')])->saveQuietly();

            return $lead->fresh();
        });
    }

    private function makeLeads(): array
    {
        $project = $this->asTenant($this->t['tenant'], fn () => Project::create(['name' => 'P', 'automation_settings' => ['sla_minutes' => 30]]));

        return [
            // Saturday afternoon: 19 wall-clock hours old, but only the 60 working minutes of Sunday so far — right on time.
            'weekend' => $this->lead('2026-12-26 12:00:00'),
            // Twenty minutes old on a Meta lead: the Meta rule says fifteen, so it is late though the flat target is sixty.
            'meta' => $this->lead('2026-12-27 06:40:00', ['platform' => 'meta']),
            // The project's own thirty minutes, forty minutes ago.
            'project' => $this->lead('2026-12-27 06:20:00', ['project_id' => $project->id]),
            // Arrived before opening: the clock starts at nine, so one hour on, exactly now.
            'early' => $this->lead('2026-12-27 05:00:00'),
            // Fresh.
            'fresh' => $this->lead('2026-12-27 06:55:00'),
        ];
    }

    public function test_team_board_and_my_day_give_the_same_late_count_for_the_same_scope(): void
    {
        $leads = $this->makeLeads();

        // Ground truth: the one definition, lead by lead.
        $expected = collect($leads)->filter(fn (Lead $l) => (FirstContactDeadline::for($l, $this->t['tenant']->settings)['state'] ?? null) === 'breached')->keys()->sort()->values()->all();
        $this->assertSame(['meta', 'project'], $expected);

        $day = $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day?owner='.$this->rep->uuid)->assertOk()->json('data');
        $team = $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day/team')->assertOk()->json('data');
        $row = collect($team['reps'])->firstWhere('id', $this->rep->uuid);

        $this->assertSame(2, $day['counts']['sla_breached']);
        $this->assertSame($day['counts']['sla_breached'], $row['breached'], 'the team board and the day count the same late leads');
        $this->assertSame(2, $row['late'], 'no overdue follow-ups here, so late is exactly the missed deadlines');
        $this->assertSame($row['breached'], $team['totals']['breached']);

        // The rows behind the chip are exactly those leads, each row carrying the breached clock.
        $rows = collect($day['items'])->filter(fn ($i) => in_array('sla_breached', $i['kinds'], true));
        $this->assertEqualsCanonicalizing([$leads['meta']->uuid, $leads['project']->uuid], $rows->pluck('id')->all());
        $this->assertSame(['breached'], $rows->pluck('sla.state')->unique()->values()->all());
    }

    public function test_the_late_number_opens_the_list_it_counted(): void
    {
        $leads = $this->makeLeads();
        // One promised follow-up that passed on a lead that is not late: late is "deadline missed OR follow-up overdue".
        Lead::withoutGlobalScopes()->whereKey($leads['fresh']->id)->update(['next_follow_up_at' => '2020-01-01 09:00:00', 'first_contact_at' => now()->subMinutes(2)]);

        $team = $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day/team')->assertOk()->json('data');
        $row = collect($team['reps'])->firstWhere('id', $this->rep->uuid);
        $this->assertSame(3, $row['late']);

        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?late=1&assigned_to='.$this->rep->uuid)->assertOk();
        $this->assertSame($row['late'], $list->json('meta.total'));
        $this->assertEqualsCanonicalizing([$leads['meta']->uuid, $leads['project']->uuid, $leads['fresh']->uuid], collect($list->json('data'))->pluck('id')->all());
    }

    public function test_tenant_isolation_another_workspaces_late_leads_are_invisible_to_this_board(): void
    {
        $this->makeLeads();
        $other = $this->provisionTenant('Other Late Co');
        $this->withoutJourney($other['tenant']);
        $otherRep = $this->makeUser($other['tenant']);
        $theirs = $this->lead('2026-12-26 03:00:00', [], $otherRep, $other['tenant']);

        $team = $this->actingAs($this->t['admin'])->getJson('/api/v1/my-day/team')->assertOk()->json('data');
        $this->assertNull(collect($team['reps'])->firstWhere('id', $otherRep->uuid));
        $this->assertSame(2, $team['totals']['breached']);

        $list = $this->actingAs($this->t['admin'])->getJson('/api/v1/leads?late=1')->assertOk();
        $this->assertNotContains($theirs->uuid, collect($list->json('data'))->pluck('id')->all());
    }
}
