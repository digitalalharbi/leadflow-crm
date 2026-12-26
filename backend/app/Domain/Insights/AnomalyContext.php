<?php

namespace App\Domain\Insights;

use App\Models\Anomaly;
use App\Models\Lead;
use Carbon\CarbonImmutable;

/**
 * What a finding needs beside its number: how far it moved, which source moved it, and the real list behind it.
 *
 * Nothing here is invented. The change is observed against expected and is `null` (a dash) when nothing was expected;
 * the driver is the platform whose own daily figure moved most against its own earlier average; the link opens the
 * Leads list with the filters that make its length the figure on the card. A kind with no honest list says `null`.
 * Reads run under the workspace's tenant scope, so another workspace's leads are in none of it.
 */
final class AnomalyContext
{
    /** @return array{change_pct:?float, href:?string, driver:?array{platform:string, observed:int, expected:float}} */
    public function for(Anomaly $anomaly): array
    {
        $observed = (float) $anomaly->observed;
        $expected = (float) $anomaly->expected;
        $day = $anomaly->detected_on ? CarbonImmutable::parse($anomaly->detected_on)->subDay() : null;

        return [
            'change_pct' => $expected > 0 ? round(($observed - $expected) / $expected * 100, 1) : null,
            'href' => $this->href($anomaly->kind, $day) ?? ($anomaly->context['frame']['link'] ?? null),
            'driver' => in_array($anomaly->kind, ['lead_spike', 'lead_drop'], true) && $day !== null && ! $anomaly->subject ? $this->driver($day) : null,
        ];
    }

    private function href(string $kind, ?CarbonImmutable $day): ?string
    {
        return match ($kind) {
            'lead_spike', 'lead_drop' => $day ? '/leads?date_from='.$day->toDateString().'&date_to='.$day->toDateString() : '/leads',
            'no_response_spike' => '/leads?view=uncontacted',
            'backlog_growth' => '/leads?view=needs_follow_up',
            default => null,
        };
    }

    /** @return array{platform:string, observed:int, expected:float}|null */
    private function driver(CarbonImmutable $day): ?array
    {
        $from = $day->subDays(14)->startOfDay();
        $rows = Lead::query()->reorder()->whereNotNull('leads.platform')->whereBetween('leads.created_at', [$from, $day->endOfDay()])
            ->selectRaw('leads.platform as p, leads.created_at::date as d, count(*) as n')->groupBy('p', 'd')->get();

        $best = null;
        foreach ($rows->groupBy('p') as $platform => $series) {
            $now = (int) ($series->firstWhere('d', $day->toDateString())->n ?? 0);
            $before = $series->where('d', '!=', $day->toDateString())->sum('n') / 14;
            $gap = abs($now - $before);

            if ($gap > 0 && ($best === null || $gap > $best['gap'])) {
                $best = ['platform' => (string) $platform, 'observed' => $now, 'expected' => round($before, 1), 'gap' => $gap];
            }
        }

        return $best === null ? null : ['platform' => $best['platform'], 'observed' => $best['observed'], 'expected' => $best['expected']];
    }
}
