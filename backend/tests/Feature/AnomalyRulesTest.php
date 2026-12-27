<?php

namespace Tests\Feature;

use App\Domain\Insights\AnomalyDetector;
use App\Models\Anomaly;
use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The four rules that read what nobody reported: a source gone quiet, opportunities nobody touches,
 * calls with no outcome, leads with no owner. Rules, not a model; each finding says why, with what
 * evidence, over which period, for which scope, how sure, what to do and where to look.
 */
class AnomalyRulesTest extends TestCase
{
    use RefreshDatabase;

    private function lead(array $t, array $a = []): Lead
    {
        return $this->asTenant($t['tenant'], function () use ($a) {
            $created = $a['created'] ?? now()->subHour();
            unset($a['created']);
            $lead = Lead::create($a + ['full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'new']);
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => $created]);

            return $lead;
        });
    }

    /** @return array<string,Anomaly> */
    private function detect(array $t): array
    {
        return $this->asTenant($t['tenant'], fn () => collect(app(AnomalyDetector::class)->run())->keyBy(fn (Anomaly $a) => $a->kind.($a->subject !== '' ? ":{$a->subject}" : ''))->all());
    }

    public function test_a_source_that_brought_leads_and_went_quiet_is_named_with_its_frame(): void
    {
        $t = $this->provisionTenant('Quiet Source');
        foreach (range(3, 16) as $ago) {
            foreach (range(1, 3) as $i) {
                $this->lead($t, ['platform' => 'snapchat', 'created' => CarbonImmutable::today()->subDays($ago)->setTime(12, 0)]);
            }
        }

        $found = $this->detect($t);

        $this->assertArrayHasKey('source_silent:snapchat', $found);
        $frame = $found['source_silent:snapchat']->context['frame'];
        $this->assertSame('workspace', $frame['scope']['kind']);
        $this->assertSame('medium', $frame['confidence']);
        $this->assertNotEmpty($frame['action']);
        $this->assertStringContainsString('platform=snapchat', $frame['link']);
        $this->assertArrayHasKey('from', $frame['period']);
    }

    public function test_a_source_still_bringing_leads_is_not_flagged(): void
    {
        $t = $this->provisionTenant('Live Source');
        foreach (range(1, 16) as $ago) {
            foreach (range(1, 3) as $i) {
                $this->lead($t, ['platform' => 'tiktok', 'created' => CarbonImmutable::today()->subDays($ago)->setTime(12, 0)]);
            }
        }

        $this->assertArrayNotHasKey('source_silent:tiktok', $this->detect($t));
    }

    public function test_opportunities_nobody_touched_for_a_week_are_found_and_recent_ones_are_not(): void
    {
        $t = $this->provisionTenant('Stalled');
        foreach (range(1, 4) as $i) {
            $l = $this->lead($t, ['status' => 'qualified']);
            DB::table('leads')->where('id', $l->id)->update(['last_contact_at' => now()->subDays(12)]);
        }
        $this->lead($t, ['status' => 'negotiation']);

        $found = $this->detect($t);

        $this->assertSame(4.0, (float) $found['stalled_opportunities']->observed);
        $this->assertStringContainsString('status[]=qualified', $found['stalled_opportunities']->context['frame']['link']);
    }

    public function test_leads_without_an_owner_after_the_grace_are_counted(): void
    {
        $t = $this->provisionTenant('Unassigned');
        foreach (range(1, 4) as $i) {
            $this->lead($t, ['created' => now()->subDays(2)]);
        }

        $found = $this->detect($t);

        $this->assertSame(4.0, (float) $found['assignment_delay']->observed);
        $this->assertStringContainsString('assigned_to=unassigned', $found['assignment_delay']->context['frame']['link']);
    }

    public function test_calls_with_no_outcome_are_found_by_their_share(): void
    {
        $t = $this->provisionTenant('Blank Outcomes');
        $lead = $this->lead($t);
        $this->asTenant($t['tenant'], function () use ($lead, $t) {
            foreach (range(1, 12) as $i) {
                DB::table('lead_activities')->insert([
                    'tenant_id' => $t['tenant']->id, 'lead_id' => $lead->id, 'uuid' => (string) Str::uuid(), 'user_id' => $t['admin']->id, 'type' => 'called',
                    'attempt_outcome' => null, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
                ]);
            }
        });

        $found = $this->detect($t);

        $this->assertSame(1.0, (float) $found['outcome_unlogged']->observed, 'one lead with blank attempts');
        $this->assertSame(100.0, (float) $found['outcome_unlogged']->context['share']);
    }

    public function test_workspace_b_never_sees_or_is_counted_in_workspace_a_findings(): void
    {
        $a = $this->provisionTenant('Rules A');
        $b = $this->provisionTenant('Rules B');
        foreach (range(1, 5) as $i) {
            $this->lead($a, ['created' => now()->subDays(2)]);
        }

        $this->assertArrayHasKey('assignment_delay', $this->detect($a));
        $this->assertArrayNotHasKey('assignment_delay', $this->detect($b));
        $this->assertSame(0, $this->asTenant($b['tenant'], fn () => Anomaly::query()->count()));
    }

    /** The figure on a finding is the length of the list its link opens. */
    private function listTotal(array $t, Anomaly $a): int
    {
        return (int) $this->actingAs($t['admin'])->getJson('/api/v1/leads?per_page=100&'.parse_url('x?'.explode('?', $a->context['frame']['link'], 2)[1] ?? '', PHP_URL_QUERY))->assertOk()->json('meta.total');
    }

    public function test_every_new_rule_opens_a_list_as_long_as_its_figure(): void
    {
        $t = $this->provisionTenant('Count Equals List');

        // assignment_delay: some unowned past the grace, one inside it, one imported, one owned.
        foreach (range(1, 4) as $i) {
            $this->lead($t, ['created' => now()->subDays(3)]);
        }
        // Inside the grace is "created today" (the detector counts whole days): two hours ago is yesterday just after midnight.
        $this->lead($t, ['created' => now()]);
        $imported = $this->lead($t, ['created' => now()->subDays(3)]);
        DB::table('leads')->where('id', $imported->id)->update(['history_imported_at' => now()]);
        $this->lead($t, ['created' => now()->subDays(3), 'assigned_to' => $t['admin']->id]);

        // stalled_opportunities: four idle, one fresh.
        foreach (range(1, 4) as $i) {
            $l = $this->lead($t, ['status' => 'appointment', 'assigned_to' => $t['admin']->id]);
            DB::table('leads')->where('id', $l->id)->update(['last_contact_at' => now()->subDays(15)]);
        }
        $this->lead($t, ['status' => 'appointment', 'assigned_to' => $t['admin']->id]);

        // outcome_unlogged: twelve attempts over six leads without an outcome.
        $this->asTenant($t['tenant'], function () use ($t) {
            foreach (range(1, 6) as $n) {
                $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+9665'.random_int(10000000, 99999999), 'status' => 'contacted', 'assigned_to' => $t['admin']->id]);
                foreach (range(1, 2) as $i) {
                    DB::table('lead_activities')->insert(['tenant_id' => $t['tenant']->id, 'lead_id' => $lead->id, 'uuid' => (string) Str::uuid(), 'user_id' => $t['admin']->id, 'type' => 'called', 'attempt_outcome' => null, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
                }
            }
        });

        // source_silent: busy before, nothing since.
        foreach (range(3, 16) as $ago) {
            foreach (range(1, 3) as $i) {
                $this->lead($t, ['platform' => 'meta', 'status' => 'contacted', 'assigned_to' => $t['admin']->id, 'created' => CarbonImmutable::today()->subDays($ago)->setTime(12, 0)]);
            }
        }

        $found = $this->detect($t);

        foreach (['assignment_delay', 'stalled_opportunities', 'outcome_unlogged', 'source_silent:meta'] as $key) {
            $this->assertArrayHasKey($key, $found, $key);
            $this->assertSame((int) $found[$key]->observed, $this->listTotal($t, $found[$key]), "{$key}: the figure is the list's length");
        }

        $this->assertSame(4, (int) $found['assignment_delay']->observed);
        $this->assertSame(4, (int) $found['stalled_opportunities']->observed);
        $this->assertSame(6, (int) $found['outcome_unlogged']->observed);
    }
}
