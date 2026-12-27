<?php

namespace Tests\Feature;

use App\Domain\Analytics\KpiRegistry;
use App\Domain\Reports\ReportTemplates;
use Tests\TestCase;

/**
 * Every non-money figure a report component can carry is decided: mapped to the KpiRegistry key that defines it (and that key is
 * safe to show outside), or named as the section's own. A figure that is neither fails here, so nobody can add one to a link by accident.
 */
class ReportFiguresMapToTheKpiRegistryTest extends TestCase
{
    public function test_every_component_figure_is_mapped_or_named_as_its_own_and_the_mapped_ones_are_external_safe(): void
    {
        $money = collect(ReportTemplates::COMPONENTS)->flatMap(fn ($c) => $c['money_metrics'] ?? [])->unique()->all();
        $figures = collect(ReportTemplates::COMPONENTS)->flatMap(fn ($c) => $c['metrics'] ?? [])->unique()->diff($money)->values();
        $safe = collect(KpiRegistry::all())->mapWithKeys(fn ($k) => [$k['key'] => KpiRegistry::EXTERNAL_SAFE[$k['key']] ?? false]);

        $undecided = $figures->reject(fn ($f) => isset(ReportTemplates::KPI_OF[$f]) || in_array($f, ReportTemplates::OWN_FIGURES, true))->values()->all();
        $this->assertSame([], $undecided, 'a figure has no registry key and is not named as the section\'s own');

        foreach (ReportTemplates::KPI_OF as $figure => $key) {
            $this->assertTrue($safe->has($key), "{$figure} maps to {$key}, which the registry does not have");
            $this->assertTrue($safe[$key], "{$figure} maps to {$key}, which is not external_safe");
            $this->assertNotContains($figure, ReportTemplates::OWN_FIGURES, "{$figure} is both mapped and own");
        }

        foreach ($money as $m) {
            $this->assertArrayNotHasKey($m, ReportTemplates::KPI_OF, "{$m} is money and cannot be mapped to a safe figure");
        }

        $stale = array_values(array_diff(ReportTemplates::OWN_FIGURES, $figures->all()));
        $this->assertSame([], $stale, 'listed as own but no component carries it');
    }
}
