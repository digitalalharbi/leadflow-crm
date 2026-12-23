<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;
use App\Enums\Role;
use App\Models\Campaign;
use App\Models\Lead;
use App\Models\MetricSnapshot;
use App\Models\ReportShare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The three boards' data contract: the component registry, the comparison section, the figures an owner may
 * choose for a component, the unsaved preview, saved layouts — and that none of it widens what a link shows.
 */
class ReportBoardsTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Boards Co');

        $this->asTenant($this->t['tenant'], function () {
            $campaign = Campaign::create(['platform' => 'meta', 'name' => 'حملة اللوحات', 'origin' => 'manual', 'status' => 'active', 'currency' => 'SAR']);
            MetricSnapshot::create(['platform' => 'meta', 'level' => 'campaign', 'campaign_id' => $campaign->id, 'date' => now()->subDay()->toDateString(), 'spend_minor' => 100_000, 'currency' => 'SAR']);

            foreach ([['contacted', null], ['won', 50_000_000]] as [$status, $value]) {
                $lead = Lead::create(['full_name' => 'سري الاسم', 'email' => 'secret.person@example.org', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => $status, 'deal_value_minor' => $value, 'assigned_to' => $this->t['admin']->id]);
                DB::table('leads')->where('id', $lead->id)->update(['campaign_ref_id' => $campaign->id, 'created_at' => now()->subDay()]);
            }
        });
    }

    private function make(array $data = []): array
    {
        return $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares', $data + ['name' => 'لوحات', 'template' => 'executive'])->assertCreated()->json('data.share');
    }

    private function open(array $share)
    {
        return $this->getJson('/api/v1/shared/reports/'.basename($share['url']));
    }

    public function test_every_section_is_in_the_registry_and_has_a_permission(): void
    {
        $components = ReportTemplates::components();
        $features = array_keys(config('features.elements'));
        // `sources` predates the permission map and is open to anyone who reads reports.
        $legacy = ['sources'];

        foreach (ReportTemplates::SECTIONS as $section) {
            $this->assertArrayHasKey($section, $components);
            $this->assertContains($components[$section]['type'], ['section', 'card', 'chart', 'table', 'funnel']);
            if (! in_array($section, $legacy, true)) {
                $this->assertContains("report.section.{$section}", $features, "{$section} has no permission in config/features.php");
            }
        }

        // The money a component can carry is a subset of what it can carry at all.
        foreach ($components as $c) {
            $this->assertSame([], array_diff($c['money_metrics'], $c['metrics']));
        }
    }

    public function test_the_comparison_board_carries_raw_values_and_only_the_money_the_report_allows(): void
    {
        $volume = $this->make(['template' => 'client', 'sections' => ['kpi_volume' => true, 'comparison' => true]]);
        $data = $this->open($volume)->assertOk()->json('data');

        $keys = array_column($data['comparison'], 'key');
        $this->assertSame(['leads', 'interested', 'visits', 'reservations', 'won'], $keys);
        $leads = collect($data['comparison'])->firstWhere('key', 'leads');
        $this->assertSame(2, $leads['current']);
        $this->assertSame(0, $leads['previous'], 'the raw value, not a percentage and not null: there really were none');
        $this->assertArrayHasKey('previous', $data['report'], 'the board names the period it compares with');
        foreach (['spend', 'cpl', 'cac', 'roas', 'revenue'] as $money) {
            $this->assertNotContains($money, $keys);
        }

        $full = $this->make(['template' => 'client', 'sections' => ['kpi_volume' => true, 'kpi_cost' => true, 'kpi_revenue' => true, 'comparison' => true]]);
        $keys = array_column($this->open($full)->json('data.comparison'), 'key');
        foreach (['spend', 'cpl', 'cac', 'roas', 'revenue'] as $money) {
            $this->assertContains($money, $keys);
        }
    }

    public function test_a_component_carries_only_the_figures_chosen_and_never_money_that_is_withheld(): void
    {
        $layout = fn (array $campaignOptions) => [
            ['key' => 'kpi_volume', 'on' => true], ['key' => 'campaigns', 'on' => true, 'options' => $campaignOptions],
        ];

        $share = $this->make(['template' => 'client', 'layout' => $layout(['metrics' => ['leads', 'spend']])]);
        $row = $this->open($share)->assertOk()->json('data.campaigns.0');
        // Spend was chosen, but this report has no cost section: it stays out. Only what was chosen, and what says which row it is, remains.
        $this->assertSame(['name', 'platform', 'leads'], array_keys($row));

        $withCost = $this->make(['template' => 'client', 'layout' => array_merge($layout(['metrics' => ['leads', 'spend']]), [['key' => 'kpi_cost', 'on' => true]])]);
        $row = $this->open($withCost)->json('data.campaigns.0');
        $this->assertEqualsCanonicalizing(['name', 'platform', 'leads', 'spend'], array_keys($row));
    }

    public function test_the_team_board_carries_only_the_figures_chosen_and_names_nothing_else(): void
    {
        $layout = fn (array $options) => [['key' => 'kpi_volume', 'on' => true], ['key' => 'team', 'on' => true] + $options];

        $share = $this->make(['template' => 'client', 'layout' => $layout(['options' => ['metrics' => ['leads', 'response_minutes']]])]);
        $row = $this->open($share)->assertOk()->json('data.team.0');
        $this->assertSame(['name', 'leads', 'response_minutes'], array_keys($row), 'what was not chosen is not in the response');

        $all = $this->make(['template' => 'client', 'layout' => $layout([])]);
        $this->assertContains('won', array_keys($this->open($all)->json('data.team.0')));
    }

    public function test_choices_are_cleaned_against_the_registry_and_old_layouts_keep_working(): void
    {
        $this->assertNull(ReportTemplates::cleanMetrics('campaigns', ['nonsense']));
        $this->assertNull(ReportTemplates::cleanMetrics('campaigns', ReportTemplates::COMPONENTS['campaigns']['metrics']), 'choosing everything is choosing nothing');
        $this->assertSame(['leads', 'won'], ReportTemplates::cleanMetrics('campaigns', ['won', 'leads', 'bogus']), 'registry order, known figures only');
        $this->assertSame(['leads', 'won'], ReportTemplates::cleanMetrics('team', ['won', 'leads']), 'the team board is a registered component: its figures can be chosen');
        $this->assertNull(ReportTemplates::cleanMetrics('attribution', ['leads']), 'a section with no choice of figures ignores one');

        // A layout saved before any of this (no options, no comparison) still reads, with the new board off.
        $share = $this->make(['template' => 'executive']);
        $row = collect($share['layout'])->firstWhere('key', 'comparison');
        $this->assertFalse($row['on']);
        $this->assertArrayNotHasKey('options', collect($share['layout'])->firstWhere('key', 'funnel'));
        $this->open($share)->assertOk();
    }

    public function test_the_unsaved_preview_builds_the_draft_and_stores_nothing(): void
    {
        $before = ReportShare::query()->count();

        $this->actingAs($this->t['admin'])->postJson('/api/v1/report-shares/draft', [
            'name' => 'مسودة', 'template' => 'client', 'days' => 30,
            'layout' => [['key' => 'kpi_volume', 'on' => true], ['key' => 'comparison', 'on' => true, 'visible_to' => 'team']],
        ])->assertOk()->assertJsonPath('data.kpis.leads', 2)->assertJsonPath('data.comparison.0.key', 'leads');

        $this->assertSame($before, ReportShare::query()->count());

        // A person who may not make reports may not preview one, nor read the saved layouts.
        $rep = $this->makeUser($this->t['tenant'], Role::Sales);
        $this->actingAs($rep)->postJson('/api/v1/report-shares/draft', ['name' => 'x', 'template' => 'client'])->assertForbidden();
        $this->actingAs($rep)->getJson('/api/v1/report-layouts')->assertForbidden();
    }

    public function test_saved_layouts_are_the_workspaces_own(): void
    {
        $other = $this->provisionTenant('Other Co');

        $made = $this->actingAs($this->t['admin'])->postJson('/api/v1/report-layouts', [
            'name' => 'قالبي', 'layout' => [['key' => 'comparison', 'on' => true, 'options' => ['metrics' => ['leads', 'won']]], ['key' => 'bogus', 'on' => true]],
        ])->assertCreated()->json('data.layout');

        $this->assertSame(['leads', 'won'], collect($made['layout'])->firstWhere('key', 'comparison')['options']['metrics']);
        $this->assertNull(collect($made['layout'])->firstWhere('key', 'bogus'), 'unknown components are dropped');
        $this->assertSame(1, count($this->actingAs($this->t['admin'])->getJson('/api/v1/report-layouts')->json('data.layouts')));

        // Tenant isolation: another workspace sees none, and cannot remove it even knowing the id.
        $this->actingAs($other['admin'])->getJson('/api/v1/report-layouts')->assertOk()->assertJsonCount(0, 'data.layouts');
        $this->actingAs($other['admin'])->deleteJson("/api/v1/report-layouts/{$made['id']}")->assertNotFound();

        $this->actingAs($this->t['admin'])->deleteJson("/api/v1/report-layouts/{$made['id']}")->assertOk();
    }

    public function test_a_shared_report_with_every_section_on_carries_no_lead_personal_data(): void
    {
        $share = $this->make(['template' => 'management', 'compare' => true]);
        $text = json_encode($this->open($share)->assertOk()->json('data'), JSON_UNESCAPED_UNICODE);

        foreach (['سري الاسم', 'secret.person@example.org', '+96655', 'example.org'] as $private) {
            $this->assertStringNotContainsString($private, $text, "'{$private}' left in a shared report");
        }
        $this->assertStringContainsString('"comparison"', $text, 'the new board is part of what was checked');
    }

    public function test_a_snapshot_keeps_what_it_froze_when_components_change_later(): void
    {
        $share = $this->make(['template' => 'client', 'sections' => ['kpi_volume' => true, 'comparison' => true]]);
        $snapshot = $this->actingAs($this->t['admin'])->postJson("/api/v1/report-shares/{$share['id']}/snapshot")->assertCreated()->json('data.share');

        $frozen = $this->open($snapshot)->assertOk()->json('data');
        $this->assertSame(2, collect($frozen['comparison'])->firstWhere('key', 'leads')['current']);

        $this->asTenant($this->t['tenant'], fn () => Lead::create(['full_name' => 'لاحق', 'phone_normalized' => '+9665599'.self::uniqueDigits(5)]));
        $this->assertSame($frozen['kpis'], $this->open($snapshot)->json('data.kpis'));
    }
}
