<?php

namespace App\Domain\Attribution;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\LeadAttribution;
use Illuminate\Support\Carbon;

/**
 * How much of the intake can say where it came from — overall, per channel, per campaign, and why the rest cannot.
 *
 * The overall figure is LeadCounters::attributionCoverage (the one definition); the breakdowns read the same current
 * attribution rows over the same eligible leads. Mohtam-confirmed facts (a lead was accepted, a reply arrived) are not
 * this: they never depend on a platform's attribution.
 */
final class AttributionCoverage
{
    /**
     * @return array{days:int,window_days:int,total:array<string,mixed>,channels:list<array<string,mixed>>,campaigns:list<array<string,mixed>>,reasons:list<array{reason:string,leads:int}>,not_evaluated:int,stages:array{opportunity:int,won:int}}
     */
    public function build(int $days = 30, ?int $projectId = null): array
    {
        $from = Carbon::now()->subDays($days);
        $leads = fn () => Lead::query()->reorder()->where('leads.created_at', '>=', $from)->when($projectId, fn ($q) => $q->where('leads.project_id', $projectId));
        $eligible = LeadCounters::rule('attribution_eligible');

        $total = LeadCounters::attributionCoverage($leads());

        $rows = $leads()->whereRaw($eligible)
            ->leftJoin('lead_attributions as la', fn ($j) => $j->on('la.lead_id', '=', 'leads.id')->where('la.is_current', true))
            ->selectRaw('la.status, la.reason, la.channel, la.campaign_key, count(*) as n')
            ->groupBy('la.status', 'la.reason', 'la.channel', 'la.campaign_key')->toBase()->get();

        $channels = [];
        $campaigns = [];
        $reasons = [];
        $notEvaluated = 0;

        foreach ($rows as $r) {
            $n = (int) $r->n;
            $evidenced = in_array($r->status, [LeadAttribution::VERIFIED, LeadAttribution::INFERRED], true);
            $channel = $r->channel ?: 'unknown';

            $c = &$channels[$channel];
            $c ??= ['channel' => $channel, 'eligible' => 0, 'verified' => 0, 'inferred' => 0, 'unattributed' => 0];
            $c['eligible'] += $n;
            $c[$r->status === LeadAttribution::VERIFIED ? 'verified' : ($r->status === LeadAttribution::INFERRED ? 'inferred' : 'unattributed')] += $n;
            unset($c);

            if ($evidenced && filled($r->campaign_key)) {
                $k = $channel.'|'.$r->campaign_key;
                $cm = &$campaigns[$k];
                $cm ??= ['channel' => $channel, 'campaign' => $r->campaign_key, 'leads' => 0, 'verified' => 0, 'inferred' => 0];
                $cm['leads'] += $n;
                $cm[$r->status] += $n;
                unset($cm);
            }

            if ($r->status === null) {
                $notEvaluated += $n;
            } elseif (! $evidenced) {
                $reasons[(string) $r->reason] = ($reasons[(string) $r->reason] ?? 0) + $n;
            }
        }

        foreach ($channels as &$c) {
            $c['percent'] = LeadCounters::rate($c['verified'] + $c['inferred'], $c['eligible']);
        }
        unset($c);

        // What the accepted leads became: the same eligible set, counted by the shared cohort rules (opportunity = qualified or past it).
        $stages = $leads()->whereRaw($eligible)->selectRaw(
            'count(*) filter (where '.LeadCounters::rule('cohort_qualified').') as opportunity, count(*) filter (where '.LeadCounters::rule('cohort_won').') as won'
        )->toBase()->first();

        arsort($reasons);
        usort($channels, fn ($a, $b) => $b['eligible'] <=> $a['eligible']);
        usort($campaigns, fn ($a, $b) => $b['leads'] <=> $a['leads']);

        return [
            'days' => $days,
            'window_days' => AttributionResolver::windowDays(),
            'total' => $total,
            'channels' => $channels,
            'campaigns' => array_slice($campaigns, 0, 30),
            'reasons' => collect($reasons)->map(fn ($n, $reason) => ['reason' => (string) $reason, 'leads' => $n])->values()->all(),
            'not_evaluated' => $notEvaluated,
            'stages' => ['opportunity' => (int) ($stages->opportunity ?? 0), 'won' => (int) ($stages->won ?? 0)],
        ];
    }
}
