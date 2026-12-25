<?php

namespace App\Domain\Analytics;

use App\Domain\Tracking\PlatformCapabilities;
use App\Models\Lead;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where leads came from, read off each lead's own platform — the attribution every workspace has, whether or not an ad
 * account is connected. Kept apart from campaign attribution (which needs synced campaigns), and named for what it is,
 * so a workspace with no ad accounts sees its real funnel by source instead of a row of zeros that reads like failure.
 */
class SourceAttribution
{
    /**
     * @return array{basis: string, rows: list<array<string, mixed>>, totals: array<string, int|float>}
     */
    public static function between(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        return self::over(fn () => Lead::query()->visibleTo($user)->whereBetween('leads.created_at', [$from, $to]));
    }

    /**
     * The same attribution over any scoped lead query (a report's period, project, platforms and owner), so a report
     * and the screen read one rule.
     *
     * @param  callable():Builder<Lead>  $scoped  a fresh scoped query on each call
     * @return array{basis: string, rows: list<array<string, mixed>>, totals: array<string, int|float>}
     */
    public static function over(callable $scoped): array
    {
        // One source per platform family, as on the tracking screen and the home screen (snap and snapchat are one).
        // The row keeps the spelling its leads use most, so the key is the one the platform report already prints,
        // and `values` lists every stored spelling so the number can open exactly the leads it counted.
        $spellings = $scoped()->reorder()->selectRaw("coalesce(nullif(leads.platform, ''), 'unknown') as raw, count(*) as n")->groupByRaw("coalesce(nullif(leads.platform, ''), 'unknown')")->toBase()->get();
        $groups = [];

        foreach ($spellings as $spelling) {
            $family = $spelling->raw === 'unknown' ? 'unknown' : (PlatformCapabilities::sourceOf($spelling->raw) ?? $spelling->raw);
            $groups[$family][$spelling->raw] = (int) $spelling->n;
        }

        // Why each source's leads were lost: one grouped query for every source, the reason the rep chose
        // (the join carries the tenant, never trusting the id alone), the three most common per source.
        $lost = $scoped()->reorder()->where('leads.status', 'lost')
            ->leftJoin('lost_reasons', fn ($j) => $j->on('lost_reasons.id', '=', 'leads.lost_reason_id')->on('lost_reasons.tenant_id', '=', 'leads.tenant_id'))
            ->selectRaw("coalesce(nullif(leads.platform, ''), 'unknown') as source, coalesce(lost_reasons.key, 'unspecified') as reason, max(lost_reasons.label) as label, count(*) as total")
            ->groupByRaw("coalesce(nullif(leads.platform, ''), 'unknown'), coalesce(lost_reasons.key, 'unspecified')")
            ->toBase()->get()->groupBy(fn ($r) => $r->source === 'unknown' ? 'unknown' : (PlatformCapabilities::sourceOf($r->source) ?? $r->source));

        $rows = collect($groups)->map(function (array $names, string $family) use ($scoped, $lost) {
            uksort($names, fn ($a, $b) => [$names[$b], $b === $family] <=> [$names[$a], $a === $family]);
            $source = (string) array_key_first($names);
            $values = array_keys($names);
            $query = $scoped()->when($family === 'unknown',
                fn ($q) => $q->where(fn ($w) => $w->whereNull('leads.platform')->orWhere('leads.platform', '')),
                fn ($q) => $q->whereIn('leads.platform', $values));
            $steps = LeadFunnel::counts($query)['steps'];
            $revenue = round(((int) (clone $query)->reorder()->where('leads.status', 'won')->sum('leads.deal_value_minor')) / 100, 2);

            // The reasons of every spelling in the family are added together before the three most common are kept.
            $reasons = ($lost[$family] ?? collect())->groupBy('reason')
                ->map(fn ($g) => (object) ['reason' => $g->first()->reason, 'label' => $g->max('label'), 'total' => $g->sum('total')])
                ->sortByDesc('total')->values();

            return ['source' => $source, 'values' => $values] + $steps + ['revenue' => $revenue, 'lost' => (int) $reasons->sum('total'),
                'lost_reasons' => $reasons->take(3)->map(fn ($r) => ['key' => $r->reason, 'label' => $r->label, 'count' => (int) $r->total])->all()];
        })->sortByDesc('leads')->values()->all();

        $totals = collect(LeadFunnel::STEPS)->mapWithKeys(fn ($k) => [$k => (int) collect($rows)->sum($k)])->all()
            + ['revenue' => round((float) collect($rows)->sum('revenue'), 2)];

        return ['basis' => 'lead_source', 'rows' => $rows, 'totals' => $totals];
    }
}
