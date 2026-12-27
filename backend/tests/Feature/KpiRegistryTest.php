<?php

namespace Tests\Feature;

use App\Domain\Analytics\KpiRegistry;
use App\Domain\Leads\LeadCounters;
use App\Domain\Leads\LeadViews;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every figure a card may show has a name, a formula in words, the rule that counts it and the list that rule opens, and
 * its count equals that list's length. Adding a figure to the list views without a definition fails here. Isolation:
 * another workspace's leads change no figure.
 */
class KpiRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_view_has_a_definition_and_a_rule_behind_it(): void
    {
        $keys = array_column(KpiRegistry::all(), 'key');

        foreach (LeadViews::KEYS as $view) {
            $this->assertContains($view, $keys, "the list view {$view} has no KPI definition");
        }
        foreach (KpiRegistry::all() as $k) {
            $this->assertNotSame('', trim($k['label']), "{$k['key']} has no name");
            $this->assertNotSame('', trim($k['formula']), "{$k['key']} has no formula");
            $this->assertContains($k['kind'], ['lead', 'step', 'money', 'ad']);
            $k['kind'] === 'lead' && $this->assertContains($k['key'], LeadCounters::KEYS, "{$k['key']} is not a lead rule");
            $this->assertStringStartsWith($k['kind'] === 'ad' ? '/campaigns' : '/leads?', $k['href']);
        }
    }

    public function test_every_figure_equals_the_length_of_the_list_it_opens_and_ignores_another_workspace(): void
    {
        $a = $this->provisionTenant('Kpi A');
        $b = $this->provisionTenant('Kpi B');

        $make = function (array $t, array $attrs, array $raw = []) {
            $this->asTenant($t['tenant'], function () use ($t, $attrs, $raw) {
                $lead = Lead::create($attrs + ['full_name' => 'ع', 'phone_normalized' => '+9665061'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $t['admin']->id]);
                DB::table('leads')->where('id', $lead->id)->update($raw);
            });
        };
        $make($a, [], ['next_follow_up_at' => now()->subDay(), 'created_at' => now()->subDays(2)]);
        $make($a, ['status' => 'contacted'], ['next_follow_up_at' => now()->addHour(), 'first_contact_at' => now()->subDays(3)]);
        $make($a, ['assigned_to' => null], ['is_priority' => true]);
        $make($a, ['status' => 'qualified'], ['qualification_status' => 'qualified']);
        $make($b, ['assigned_to' => null], ['is_priority' => true, 'next_follow_up_at' => now()->subDay(), 'created_at' => now()->subDays(3)]);
        $make($b, ['status' => 'qualified'], ['qualification_status' => 'qualified']);

        $make($a, ['status' => 'won', 'deal_value_minor' => 250000], ['updated_at' => now()]);
        $make($b, ['status' => 'won', 'deal_value_minor' => 900000], ['updated_at' => now()]);

        $this->actingAs($a['admin']);

        foreach ($this->getJson('/api/v1/kpis')->assertOk()->json('data.kpis') as $k) {
            if ($k['kind'] === 'ad') {
                continue; // numbers over snapshots, pinned by AdKpisTest
            }
            $list = (int) $this->getJson('/api/v1'.$k['href'].'&per_page=100')->assertOk()->json('meta.total');
            $this->assertSame($k['count'], $list, "{$k['key']} on the card is not the list it opens");
            if ($k['key'] === 'won_revenue') {
                $this->assertSame(250000, $k['value'], "workspace B's deal is not counted");
            }
        }
    }

    public function test_the_endpoint_serves_the_registry_to_a_signed_in_person_only(): void
    {
        $a = $this->provisionTenant('Kpi C');

        $this->getJson('/api/v1/kpis')->assertUnauthorized();
        $rows = $this->actingAs($a['admin'])->getJson('/api/v1/kpis')->assertOk()->json('data.kpis');
        $this->assertCount(count(KpiRegistry::all()), $rows);
        $this->assertArrayHasKey('formula', $rows[0]);
    }
}
