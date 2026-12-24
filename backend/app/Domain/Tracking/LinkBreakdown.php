<?php

namespace App\Domain\Tracking;

use App\Models\TrackingEvent;
use Illuminate\Support\Carbon;

/**
 * Who clicked, in two grouped queries for any number of links: the device split and where the taps came from.
 *
 * Counted clicks only — a filtered robot is not a device. "Where from" is the page the tap happened on (the referrer's
 * host), or "direct" when the app or browser sent none; a social app's in-app browser often sends none, so "direct"
 * means "not known", never "typed the address".
 */
class LinkBreakdown
{
    /**
     * @param  list<int>  $linkIds
     * @return array<int,array{devices:array<string,int>,sources:list<array{source:string,count:int}>,filtered:array<string,int>}>
     */
    public function for(array $linkIds, ?Carbon $since = null): array
    {
        $out = [];

        foreach ($linkIds as $id) {
            $out[$id] = ['devices' => ['mobile' => 0, 'desktop' => 0, 'tablet' => 0, 'unknown' => 0], 'sources' => [], 'filtered' => []];
        }

        if ($linkIds === []) {
            return $out;
        }

        $clicks = TrackingEvent::query()->whereIn('tracking_link_id', $linkIds)->whereIn('event_type', ['click', 'whatsapp_click', 'call_click'])
            ->whereRaw("meta->>'via' = 'link'")->when($since, fn ($q) => $q->where('occurred_at', '>=', $since));

        foreach ((clone $clicks)->selectRaw("tracking_link_id, coalesce(device, 'unknown') as device, count(*) as n")->groupBy('tracking_link_id', 'device')->get() as $row) {
            $out[$row->tracking_link_id]['devices'][$row->device] = (int) $row->n;
        }

        $sources = (clone $clicks)->selectRaw("tracking_link_id, coalesce(nullif(substring(referrer from '^https?://([^/]+)'), ''), 'direct') as source, count(*) as n")
            ->groupBy('tracking_link_id', 'source')->orderByDesc('n')->get()->groupBy('tracking_link_id');

        foreach ($sources as $id => $rows) {
            $out[$id]['sources'] = $rows->take(4)->map(fn ($r) => ['source' => (string) $r->source, 'count' => (int) $r->n])->values()->all();
        }

        $filtered = TrackingEvent::query()->whereIn('tracking_link_id', $linkIds)->where('event_type', 'filtered_click')->when($since, fn ($q) => $q->where('occurred_at', '>=', $since))
            ->selectRaw("tracking_link_id, meta->>'reason' as reason, count(*) as n")->groupBy('tracking_link_id', 'reason')->get();

        foreach ($filtered as $row) {
            $out[$row->tracking_link_id]['filtered'][(string) $row->reason] = (int) $row->n;
        }

        return $out;
    }
}
