<?php

namespace App\Domain\Tracking;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one read behind the links centre: this period against the one before it, the funnel from the first tap to the
 * result, a small trend per link, and — kept apart — the leads that no link can claim.
 *
 * It composes {@see LinkAnalytics} (the same counting every other screen uses); it never recounts. Everything is scoped
 * by the tenant's global scope, so one workspace cannot see another's links, events or leads.
 */
class LinkCentre
{
    public function __construct(private LinkAnalytics $analytics) {}

    /** @return array<string,mixed> */
    public function build(int $days, bool $withMoney, ?string $channel = null): array
    {
        $to = now()->endOfDay();
        $from = now()->subDays($days - 1)->startOfDay();
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $from->copy()->subDays($days);

        $ids = TrackingLink::query()->when($channel, fn ($q, $c) => $q->where('channel', $c))->pluck('id')->all();
        $now = $this->analytics->forLinks($ids, $from, $to, $withMoney);
        $before = $this->analytics->forLinks($ids, $prevFrom, $prevTo, $withMoney);

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days],
            'counts' => $now['counts'],
            'previous' => $before['counts'],
            'funnel' => $now['funnel'],
            'trend' => $now['trend'],
            'unknown' => $this->unknown($from, $to, $prevFrom, $prevTo),
            'sparks' => $this->sparks($ids, $from, $to),
        ];
    }

    /**
     * Leads created in the period that no tracking link was the first touch of. Said as "unknown", never folded into a link
     * and never dropped: the gap between all leads and the claimed ones is the finding.
     *
     * Counted over {@see LeadCounters} `attribution_eligible` (no manual entry, no imported history, no merged duplicate),
     * the same base the home's attribution coverage uses, so this number and that one cannot disagree. `total` is every
     * lead of the period, so a reader can see what the eligible base left out. `sources` is the decision list: each
     * platform that sent unclaimed leads and whether any live link exists for it.
     *
     * @return array{leads:int, claimed:int, previous:int, total:int, sources:list<array{platform:string, leads:int, has_link:bool}>}
     */
    private function unknown(Carbon $from, Carbon $to, Carbon $prevFrom, Carbon $prevTo): array
    {
        $eligible = LeadCounters::rule('attribution_eligible');
        $base = fn (Carbon $a, Carbon $b) => Lead::query()->reorder()->whereBetween('leads.created_at', [$a, $b])->whereRaw($eligible);
        $count = fn (Carbon $a, Carbon $b, bool $claimed) => $base($a, $b)
            ->when($claimed, fn ($q) => $q->whereNotNull('first_touch_link_id'), fn ($q) => $q->whereNull('first_touch_link_id'))->count();

        $linked = TrackingLink::query()->where('is_active', true)->pluck('channel')->filter()->map(fn ($c) => strtolower((string) $c))->unique()->all();
        $sources = $base($from, $to)->whereNull('first_touch_link_id')
            ->selectRaw("coalesce(nullif(lower(leads.platform), ''), 'unknown') as platform, count(*) as n")->groupBy('platform')->orderByDesc('n')->limit(8)->get()
            ->map(fn ($r) => ['platform' => (string) $r->platform, 'leads' => (int) $r->n, 'has_link' => in_array((string) $r->platform, $linked, true)])->all();

        return [
            'leads' => $count($from, $to, false),
            'claimed' => $count($from, $to, true),
            'previous' => $count($prevFrom, $prevTo, false),
            'total' => Lead::query()->reorder()->whereBetween('leads.created_at', [$from, $to])->count(),
            'sources' => $sources,
        ];
    }

    /**
     * Per link, day by day: taps and leads, every day present so a sparkline has no gaps to guess at.
     *
     * @param  list<int>  $ids
     * @return array<int, array{clicks:list<int>, leads:list<int>}> keyed by link id
     */
    private function sparks(array $ids, Carbon $from, Carbon $to): array
    {
        if ($ids === []) {
            return [];
        }

        $taps = TrackingEvent::query()->whereIn('tracking_link_id', $ids)->whereBetween('occurred_at', [$from, $to])
            ->whereRaw("(event_type = 'click' or meta->>'via' = 'link')")
            ->selectRaw('tracking_link_id as id, (occurred_at)::date as day, count(*) as n')->groupBy('tracking_link_id', DB::raw('(occurred_at)::date'))->get();
        $leads = Lead::query()->reorder()->whereIn('first_touch_link_id', $ids)->whereBetween('leads.created_at', [$from, $to])
            ->selectRaw('first_touch_link_id as id, (leads.created_at)::date as day, count(*) as n')->groupBy('first_touch_link_id', DB::raw('(leads.created_at)::date'))->get();

        $days = [];
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            $days[] = $d->toDateString();
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['clicks' => array_fill(0, count($days), 0), 'leads' => array_fill(0, count($days), 0)];
        }
        $index = array_flip($days);
        foreach ([['clicks', $taps], ['leads', $leads]] as [$key, $rows]) {
            foreach ($rows as $r) {
                if (isset($index[(string) $r->day])) {
                    $out[(int) $r->id][$key][$index[(string) $r->day]] = (int) $r->n;
                }
            }
        }

        return $out;
    }
}
