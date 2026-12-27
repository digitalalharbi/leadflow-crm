<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationCentre;
use App\Domain\Automation\AutomationInsights;
use App\Domain\Ingestion\IngestionInsights;
use App\Domain\Tracking\TrackingHealth;
use App\Enums\ActivityType;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\AutomationActionLog;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSourceEvent;
use App\Models\Project;
use App\Services\Analytics\DashboardAnalytics;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Every daily series is cut by the workspace's calendar day, and its zero-filled keys are the same days. Time is frozen at noon UTC
 * on the 27th; an event at 20:30 UTC and one at 21:30 UTC on the 26th are both the 26th in a UTC workspace and the 26th and the
 * 27th in Riyadh. One test per series, two workspaces each.
 */
class WorkspaceDaySeriesTest extends TestCase
{
    use RefreshDatabase;

    private const EARLY = '2026-12-26 20:30:00';

    private const LATE = '2026-12-26 21:30:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-27 12:00:00', 'UTC'));
        Event::fake([LeadCreated::class, LeadSignal::class, LeadAssigned::class, LeadStageChanged::class, LeadWon::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function workspace(string $name, string $zone): array
    {
        $t = $this->provisionTenant($name);
        $this->asTenant($t['tenant'], fn () => $t['tenant']->settings->forceFill(['timezone' => $zone])->save());
        $t['admin']->refresh();

        return $t;
    }

    /** @return array{0:array,1:array} Riyadh workspace, UTC workspace */
    private function both(): array
    {
        return [$this->workspace('Series R', 'Asia/Riyadh'), $this->workspace('Series U', 'UTC')];
    }

    private function lead(array $t): Lead
    {
        return Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'assigned_to' => $t['admin']->id, 'project_id' => null]);
    }

    /** Assert a series read as day => count: the early and late event share the 26th in UTC, split across the 26th and 27th in Riyadh. */
    private function assertSplit(callable $series): void
    {
        [$r, $u] = $this->both();
        $this->seed26($r);
        $this->seed26($u);

        $this->assertSame([1, 1], $this->asTenant($r['tenant'], fn () => $series($r, '2026-12-26', '2026-12-27')), 'Riyadh');
        $this->assertSame([2, 0], $this->asTenant($u['tenant'], fn () => $series($u, '2026-12-26', '2026-12-27')), 'UTC');
    }

    private function seed26(array $t): void
    {
        $this->asTenant($t['tenant'], fn () => $this->seedFor($t));
    }

    /** Filled by each test through $this->seeder. */
    private ?\Closure $seeder = null;

    private function seedFor(array $t): void
    {
        ($this->seeder)($t);
    }

    public function test_the_dashboard_series(): void
    {
        $this->seeder = function (array $t) {
            foreach ([self::EARLY, self::LATE] as $at) {
                DB::table('leads')->where('id', $this->lead($t)->id)->update(['created_at' => $at]);
            }
        };
        $this->assertSplit(function (array $t, string $a, string $b) {
            $by = collect(app(DashboardAnalytics::class)->dailySeries(Lead::query(), 3))->pluck('count', 'key');

            return [$by[$a], $by[$b]];
        });
    }

    public function test_the_project_sparkline_and_the_dashboard_trend(): void
    {
        [$r, $u] = $this->both();
        foreach ([$r, $u] as $t) {
            $this->asTenant($t['tenant'], function () use ($t) {
                $project = Project::create(['name' => 'مشروع', 'status' => 'active']);
                foreach ([self::EARLY, self::LATE] as $at) {
                    $lead = $this->lead($t);
                    DB::table('leads')->where('id', $lead->id)->update(['created_at' => $at, 'project_id' => $project->id]);
                }
            });
        }

        // Fourteen days, today last: the 26th is index 12, the 27th index 13.
        foreach ([[$r, [1, 1]], [$u, [2, 0]]] as [$t, $expected]) {
            $trend = $this->actingAs($t['admin'])->getJson('/api/v1/projects')->assertOk()->json('data.metrics.0.trend');
            $this->assertSame($expected, [$trend[12], $trend[13]], 'project sparkline');

            $chart = $this->actingAs($t['admin'])->getJson('/api/v1/dashboard')->assertOk()->json('data.charts.trend');
            $by = collect($chart)->pluck('count', 'key');
            $this->assertSame($expected, [$by['2026-12-26'], $by['2026-12-27']], 'dashboard trend');
        }
    }

    public function test_the_automation_series(): void
    {
        $this->seeder = function (array $t) {
            $rule = AutomationRule::create(['name' => 'قاعدة', 'trigger' => 'lead.created', 'conditions' => [], 'actions' => [['type' => 'add_note', 'body' => 'x']]]);
            foreach ([self::EARLY, self::LATE] as $at) {
                $lead = $this->lead($t);
                $run = AutomationRun::create(['lead_id' => $lead->id, 'automation_rule_id' => $rule->id, 'trigger' => 'lead.created', 'outcome' => 'applied', 'applied_actions' => []]);
                DB::table('automation_runs')->where('id', $run->id)->update(['created_at' => $at]);
                $log = AutomationActionLog::create(['lead_id' => $lead->id, 'automation_rule_id' => $rule->id, 'rule_name' => 'قاعدة', 'action_type' => 'add_note', 'mode' => 'auto', 'result' => AutomationActionLog::COMPLETED, 'happened_at' => $at]);
                DB::table('automation_action_logs')->where('id', $log->id)->update(['happened_at' => $at]);
                $act = LeadActivity::create(['lead_id' => $lead->id, 'user_id' => $t['admin']->id, 'type' => ActivityType::Called]);
                DB::table('lead_activities')->where('id', $act->id)->update(['created_at' => $at]);
            }
        };

        $this->assertSplit(function (array $t, string $a, string $b) {
            $runs = collect(app(AutomationInsights::class)->daily(3))->pluck('applied', 'date');

            return [$runs[$a], $runs[$b]];
        });

        foreach (['automated', 'human'] as $kind) {
            $this->assertSplit(function (array $t, string $a, string $b) use ($kind) {
                $m = new ReflectionMethod(AutomationCentre::class, 'humanVsAutomated');
                $rows = collect($m->invoke(app(AutomationCentre::class), 3))->pluck($kind, 'date');

                return [$rows[$a], $rows[$b]];
            });
        }
    }

    public function test_the_ingestion_and_tracking_series(): void
    {
        $this->seeder = function (array $t) {
            foreach ([self::EARLY, self::LATE] as $at) {
                $lead = $this->lead($t);
                LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'platform' => 'meta', 'provider_lead_id' => 'pl-'.$lead->id, 'received_at' => $at, 'was_duplicate' => false]);
            }
        };

        $this->assertSplit(function (array $t, string $a, string $b) {
            $by = collect(app(IngestionInsights::class)->daily(3))->pluck('accepted', 'date');

            return [$by[$a], $by[$b]];
        });

        $this->assertSplit(function (array $t, string $a, string $b) {
            $m = new ReflectionMethod(TrackingHealth::class, 'trend');
            $series = $m->invoke(app(TrackingHealth::class), 3)['meta'] ?? [0, 0, 0];

            // Three days, oldest first: the 25th, 26th, 27th.
            return [$series[1], $series[2]];
        });
    }
}
