<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A finding says why (the rule, the history, the sample, the line in force) and opens the list it counted. */
class AnomalyEvidenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_campaign_finding_links_to_its_own_leads_and_another_workspace_sees_none_of_them(): void
    {
        $a = $this->provisionTenant('Evidence A');
        $b = $this->provisionTenant('Evidence B');

        $uuid = $this->asTenant($a['tenant'], function () {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'ev1', 'name' => 'حملة أ', 'origin' => 'sync', 'status' => 'active']);
            foreach (range(1, 4) as $i) {
                Lead::create(['full_name' => "عميل {$i}", 'phone_normalized' => '+9665077'.self::uniqueDigits(5), 'status' => 'new', 'campaign_ref_id' => $c->id]);
            }
            Anomaly::create(['kind' => 'spend_no_qualified', 'subject' => 'حملة أ', 'severity' => 'warning', 'detected_on' => now()->toDateString(), 'observed' => 500, 'expected' => 0, 'context' => ['leads' => 4, 'campaign' => $c->uuid]]);

            return $c->uuid;
        });

        $items = $this->actingAs($a['admin'])->getJson('/api/v1/insights')->assertOk()->json('data.anomalies');
        $item = collect($items)->firstWhere('kind', 'spend_no_qualified');
        $this->assertSame("/leads?campaign_ref={$uuid}", $item['href']);
        $this->assertSame('spend_no_qualified', $item['why']['rule']);
        $this->assertSame(4, $item['why']['sample']);
        $this->assertNull($item['why']['threshold'], 'a money line is not repeated in the why block');
        $this->assertSame(4, $this->actingAs($a['admin'])->getJson("/api/v1/leads?campaign_ref={$uuid}")->json('meta.total'), 'the card count is the list it opens');
        $this->assertSame(0, $this->actingAs($b['admin'])->getJson("/api/v1/leads?campaign_ref={$uuid}")->json('meta.total'));
        $this->assertSame([], $this->actingAs($b['admin'])->getJson('/api/v1/insights')->json('data.anomalies'));
    }

    public function test_qualified_rate_drop_opens_the_week_it_judged_with_the_workspaces_own_line(): void
    {
        $t = $this->provisionTenant('Evidence C');
        $this->asTenant($t['tenant'], fn () => Anomaly::create(['kind' => 'qualified_rate_drop', 'subject' => '', 'severity' => 'warning', 'detected_on' => now()->toDateString(), 'observed' => 10, 'expected' => 20, 'context' => ['leads' => 60, 'baseline_leads' => 90, 'from' => '2026-12-18', 'to' => '2026-12-24']]));

        $item = collect($this->actingAs($t['admin'])->getJson('/api/v1/insights')->json('data.anomalies'))->firstWhere('kind', 'qualified_rate_drop');

        $this->assertSame('/leads?date_from=2026-12-18&date_to=2026-12-24', $item['href']);
        $this->assertSame(30.0, (float) $item['why']['threshold'], 'the default line, until the workspace sets its own');
        $this->assertSame('high', $item['why']['confidence']);
    }
}
