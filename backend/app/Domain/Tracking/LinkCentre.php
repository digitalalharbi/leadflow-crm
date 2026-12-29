<?php

namespace App\Domain\Tracking;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\TrackingEvent;
use App\Models\TrackingLink;
use App\Support\WorkspaceDay;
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
    public function __construct(private LinkAnalytics $analytics, private LinkStats $stats) {}

    /** @return array<string,mixed> */
    public function build(int $days, bool $withMoney, ?string $channel = null): array
    {
        $to = WorkspaceDay::end();
        $from = WorkspaceDay::daysAgo($days - 1);
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $from->copy()->subDays($days);

        $ids = TrackingLink::query()->when($channel, fn ($q, $c) => $q->where('channel', $c))->pluck('id')->all();
        $now = $this->analytics->forLinks($ids, $from, $to, $withMoney);
        $before = $this->analytics->forLinks($ids, $prevFrom, $prevTo, $withMoney);

        $weakest = $this->judge($channel, $from);

        return [
            'range' => ['from' => WorkspaceDay::date($from), 'to' => WorkspaceDay::date($to), 'days' => $days],
            'counts' => $now['counts'],
            'previous' => $before['counts'],
            'funnel' => $now['funnel'],
            'trend' => $now['trend'],
            'unknown' => $this->unknown($from, $to, $prevFrom, $prevTo),
            'sparks' => $this->sparks($ids, $from, $to),
            'weakest' => $weakest['weakest'],
            'states' => $weakest['states'],
        ];
    }

    /** A link or campaign is judged only once it has this many taps; fewer is noise, not a finding. */
    public const JUDGED_FROM = 20;

    /**
     * What every link of the workspace is doing, and which one (and which campaign) is the weakest, from EVERY link and from
     * the very numbers the link cards show ({@see LinkStats}: one definition of a tap, one of a lead), never from the page the
     * screen happened to load. States follow the card rules: paused, expired, quiet (live, no tap), leaky (taps, no lead),
     * earning, running. Tenant scope applies to every query.
     *
     * @return array{weakest: array{link: array<string,mixed>|null, campaign: array<string,mixed>|null}, states: array<string,int>}
     */
    private function judge(?string $channel, Carbon $from): array
    {
        $states = ['paused' => 0, 'expired' => 0, 'quiet' => 0, 'leaky' => 0, 'earning' => 0, 'running' => 0, 'attention' => 0];
        $links = TrackingLink::query()->with('campaign:id,uuid,name')->when($channel, fn ($q, $c) => $q->where('channel', $c))->get();
        if ($links->isEmpty()) {
            return ['weakest' => ['link' => null, 'campaign' => null], 'states' => $states];
        }
        $stats = $this->stats->for($links->pluck('id')->all(), $from);

        $rows = $links->map(fn (TrackingLink $l) => ['link' => $l, 'clicks' => (int) $stats[$l->id]['clicks'], 'leads' => (int) $stats[$l->id]['leads']]);
        foreach ($rows as $r) {
            $state = ! $r['link']->is_active ? 'paused' : (! $r['link']->isLive() ? 'expired' : ($r['leads'] > 0 ? 'earning' : ($r['clicks'] === 0 ? 'quiet' : ($r['clicks'] >= self::JUDGED_FROM ? 'leaky' : 'running'))));
            $states[$state]++;
        }
        $states['attention'] = $states['expired'] + $states['quiet'] + $states['leaky'];

        $rate = fn (int $clicks, int $n): ?float => $clicks > 0 ? round($n / $clicks * 100, 1) : null;
        $average = $rate((int) $rows->sum('clicks'), (int) $rows->sum('leads'));

        $live = $rows->filter(fn ($r) => $r['link']->is_active && $r['link']->isLive() && $r['clicks'] >= self::JUDGED_FROM);
        $pick = $live->filter(fn ($r) => $r['leads'] === 0)->sortByDesc('clicks')->first();
        $reason = 'no_leads';
        if (! $pick && $average !== null) {
            $reason = 'below_average';
            $pick = $live->filter(fn ($r) => $rate($r['clicks'], $r['leads']) < $average / 2)->sortBy(fn ($r) => $rate($r['clicks'], $r['leads']))->first();
        }
        $link = $pick ? [
            'id' => $pick['link']->uuid, 'token' => $pick['link']->token, 'name' => $pick['link']->name, 'channel' => $pick['link']->channel,
            'clicks' => $pick['clicks'], 'leads' => $pick['leads'], 'rate' => $rate($pick['clicks'], $pick['leads']), 'average' => $average, 'reason' => $reason,
        ] : null;

        // Campaigns: the unnamed bucket is never named as a campaign (its links are simply not grouped under one).
        $groups = $rows->filter(fn ($r) => $r['link']->campaign !== null)->groupBy(fn ($r) => $r['link']->campaign->uuid)->map(function ($g) use ($rate) {
            $clicks = (int) $g->sum('clicks');
            $n = (int) $g->sum('leads');

            return ['id' => $g->first()['link']->campaign->uuid, 'name' => $g->first()['link']->campaign->name, 'clicks' => $clicks, 'leads' => $n, 'rate' => $rate($clicks, $n),
                'link_ids' => $g->map(fn ($r) => $r['link']->uuid)->values()->all()];
        })->filter(fn ($c) => $c['clicks'] >= self::JUDGED_FROM);
        $worst = $groups->filter(fn ($c) => $c['rate'] === 0.0 || ($average !== null && $c['rate'] < $average / 2))
            ->sortBy([['rate', 'asc'], ['clicks', 'desc']])->first();

        return ['weakest' => ['link' => $link, 'campaign' => $worst ? $worst + ['average' => $average] : null], 'states' => $states];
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
            ->selectRaw('tracking_link_id as id, '.WorkspaceDay::sqlDay('occurred_at').' as day, count(*) as n')->groupBy('tracking_link_id', DB::raw(WorkspaceDay::sqlDay('occurred_at')))->get();
        $leads = Lead::query()->reorder()->whereIn('first_touch_link_id', $ids)->whereBetween('leads.created_at', [$from, $to])
            ->selectRaw('first_touch_link_id as id, '.WorkspaceDay::sqlDay('leads.created_at').' as day, count(*) as n')->groupBy('first_touch_link_id', DB::raw(WorkspaceDay::sqlDay('leads.created_at')))->get();

        $days = [];
        foreach (WorkspaceDay::datesBetween($from, $to) as $d) {
            $days[] = $d;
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
