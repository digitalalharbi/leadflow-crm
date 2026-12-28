<?php

namespace App\Domain\Insights;

use App\Models\Anomaly;
use App\Models\Lead;
use App\Models\Project;
use App\Models\TenantSetting;
use App\Support\WorkspaceDay;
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
    /** Days of the workspace's own history each rule compares against (see AnomalyDetector). */
    private const BASELINE_DAYS = ['lead_spike' => 14, 'lead_drop' => 14, 'cpl_spike' => 14, 'qualified_rate_drop' => 21, 'no_response_spike' => 14, 'tracking_drop' => 14, 'backlog_growth' => 8, 'spend_no_qualified' => 7, 'manual_spend_stale' => 14];

    /**
     * Why it was raised, in counts: the rule, the history it was compared with, how many records stand behind it and the
     * line in force for this workspace (or its project), never a fixed number and never an amount in this block.
     *
     * @return array{rule:string, baseline_days:int, sample:?int, threshold:?float, threshold_unit:?string, confidence:string}
     */
    private function why(Anomaly $anomaly): array
    {
        $cfg = AnomalySettings::for(TenantSetting::query()->first(), $anomaly->project_id ? Project::query()->find($anomaly->project_id) : null);
        $meta = AnomalySettings::ALERTS[$anomaly->kind] ?? ['key' => null, 'unit' => null];
        $ctx = (array) $anomaly->context;
        $sample = isset($ctx['leads']) ? (int) $ctx['leads'] : null;

        return [
            'rule' => $anomaly->kind,
            'baseline_days' => self::BASELINE_DAYS[$anomaly->kind] ?? 14,
            'sample' => $sample,
            // A money line is not repeated here: the block is counts and percents only.
            'threshold' => $meta['key'] !== null && $meta['unit'] !== 'money' ? (float) $cfg->value($anomaly->kind) : null,
            'threshold_unit' => $meta['unit'] === 'money' ? null : $meta['unit'],
            'confidence' => $sample === null ? 'medium' : ($sample >= 50 ? 'high' : ($sample >= 15 ? 'medium' : 'low')),
        ];
    }

    /** @return array{change_pct:?float, href:?string, driver:?array{platform:string, observed:int, expected:float}} */
    public function for(Anomaly $anomaly): array
    {
        $observed = (float) $anomaly->observed;
        $expected = (float) $anomaly->expected;
        $day = $anomaly->detected_on ? CarbonImmutable::parse($anomaly->detected_on)->subDay() : null;

        return [
            'change_pct' => $expected > 0 ? round(($observed - $expected) / $expected * 100, 1) : null,
            'href' => $this->href($anomaly->kind, $day, (array) $anomaly->context) ?? ($anomaly->context['frame']['link'] ?? null),
            'why' => $this->why($anomaly),
            'driver' => in_array($anomaly->kind, ['lead_spike', 'lead_drop'], true) && $day !== null && ! $anomaly->subject ? $this->driver($day) : null,
        ];
    }

    private function href(string $kind, ?CarbonImmutable $day, array $ctx = []): ?string
    {
        return match ($kind) {
            'lead_spike', 'lead_drop' => $day ? '/leads?date_from='.$day->toDateString().'&date_to='.$day->toDateString() : '/leads',
            'no_response_spike' => '/leads?view=uncontacted',
            'backlog_growth' => '/leads?view=needs_follow_up',
            // The leads of the week that was judged: its length is the sample the finding names.
            'qualified_rate_drop' => isset($ctx['from'], $ctx['to']) ? '/leads?date_from='.$ctx['from'].'&date_to='.$ctx['to'] : null,
            // The leads of the campaign that was judged.
            'spend_no_qualified', 'manual_spend_stale' => ! empty($ctx['campaign']) ? '/leads?campaign_ref='.$ctx['campaign'] : null,
            default => null,
        };
    }

    /** @return array{platform:string, observed:int, expected:float}|null */
    private function driver(CarbonImmutable $day): ?array
    {
        $from = $day->subDays(14)->startOfDay();
        $rows = Lead::query()->reorder()->whereNotNull('leads.platform')->whereBetween('leads.created_at', [$from, $day->endOfDay()])
            ->selectRaw('leads.platform as p, '.WorkspaceDay::sqlDay('leads.created_at').' as d, count(*) as n')->groupBy('p', 'd')->get();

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
