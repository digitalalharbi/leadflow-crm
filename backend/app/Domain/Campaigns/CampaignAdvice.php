<?php

namespace App\Domain\Campaigns;

use App\Domain\Analytics\LeadFunnel;
use App\Models\Lead;
use App\Models\RecommendedAction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What to do about a campaign that buys leads nobody qualifies, who decides it, and what came of it.
 *
 * A campaign is flagged only on its own numbers against the workspace's own: at least `MIN_LEADS` leads and a qualified
 * share under half of everyone's. The advice is carried by the shared recommended-action contract (signal = the campaign,
 * action = pause_campaign, a sensitive one that only an admin or a manager approves and that never runs by itself).
 * After it was carried out, the same campaign's qualified share in the window before and since is read from the one funnel
 * rule, so the effect is a measurement per campaign, next to the contract's own workspace-wide count.
 */
class CampaignAdvice
{
    public const MIN_LEADS = 10;

    /** How far back the "before" side of an executed action looks. */
    public const BEFORE_DAYS = 30;

    /** The workspace-wide rule an approved pause is measured on (the contract counts one LeadCounters rule). */
    public const METRIC = 'wrong_fit';

    /**
     * @param  list<array<string, mixed>>  $campaigns  the campaign rows of the period (CampaignMetrics::rows)
     * @param  list<array<string, mixed>>  $sources  the source rows (SourceAttribution), each with its `family`
     * @param  list<array<string, mixed>>  $ads  the ad rows (CreativePerformance::rows)
     * @return list<array<string, mixed>>
     */
    public function for(array $campaigns, array $sources = [], array $ads = []): array
    {
        // Each level is judged against its own workspace-wide base, never against another level's.
        $levels = [
            'campaign' => ['rows' => $campaigns, 'ref' => fn ($r) => $r['id'], 'action' => 'pause_campaign', 'live' => fn ($r) => $r['status'] === 'active'],
            'source' => ['rows' => array_values(array_filter($sources, fn ($r) => ($r['family'] ?? 'unknown') !== 'unknown')), 'ref' => fn ($r) => $r['family'], 'action' => 'review_source', 'live' => fn () => true],
            'ad' => ['rows' => $ads, 'ref' => fn ($r) => $r['id'], 'action' => 'review_source', 'live' => fn ($r) => $r['status'] === 'active'],
        ];

        // The latest live action per signal (a dismissed one is no longer a decision, so the advice returns).
        $refs = collect($levels)->flatMap(fn ($l) => array_map($l['ref'], $l['rows']))->unique()->values();
        $actions = RecommendedAction::query()
            ->where('signal_kind', 'recommendation')->whereIn('action', ['pause_campaign', 'review_source'])->where('status', '!=', RecommendedAction::DISMISSED)
            ->whereIn('signal_ref', $refs)->latest('id')->get()->unique(fn ($a) => $a->action.'|'.$a->signal_ref)->keyBy(fn ($a) => $a->action.'|'.$a->signal_ref);

        $names = User::query()->whereIn('id', $actions->flatMap(fn ($a) => [$a->proposed_by_user_id, $a->decided_by, $a->executed_by])->filter()->unique())->pluck('name', 'id');
        $impact = $this->impact($actions->filter(fn ($a) => $a->action === 'pause_campaign' && $a->status === RecommendedAction::EXECUTED && $a->executed_at));

        $out = [];

        foreach ($levels as $level => $spec) {
            $leads = array_sum(array_column($spec['rows'], 'leads'));
            $base = $leads > 0 ? array_sum(array_column($spec['rows'], 'qualified')) / $leads : null;

            foreach ($spec['rows'] as $r) {
                $ref = ($spec['ref'])($r);
                $a = $actions->get($spec['action'].'|'.$ref);
                $rate = $r['leads'] > 0 ? $r['qualified'] / $r['leads'] : null;
                $noisy = $base !== null && $rate !== null && $r['leads'] >= self::MIN_LEADS && $rate < $base / 2 && ($spec['live'])($r);
                $done = $a && $a->status === RecommendedAction::EXECUTED;

                if (! $noisy && ! $done) {
                    continue;
                }

                $out[] = [
                    'level' => $level,
                    'subject' => ['id' => $ref, 'name' => $r['name'] ?? $r['source'] ?? $ref, 'platform' => $r['platform'] ?? $r['family'] ?? null],
                    'what' => ['leads' => $r['leads'], 'qualified' => $r['qualified'], 'rate' => $rate === null ? null : round($rate * 100, 1), 'base' => $base === null ? null : round($base * 100, 1)],
                    'why' => 'low_quality',
                    'action' => $spec['action'],
                    'metric' => self::METRIC,
                    'recommended' => $a ? [
                        'id' => $a->uuid,
                        'status' => $a->status,
                        'proposed_by' => $names[$a->proposed_by_user_id] ?? null,
                        'decided_by' => $names[$a->decided_by] ?? null,
                        'executed_by' => $names[$a->executed_by] ?? null,
                        'baseline' => $a->baseline,
                        'after' => $a->after,
                    ] : null,
                    'state' => $done ? 'done' : ($a ? 'waiting' : 'advice'),
                    'impact' => $impact[$a?->id] ?? null,
                ];
            }
        }

        return $out;
    }

    /**
     * Before and since, per carried-out action: leads and the qualified ones (the funnel's rule) in the thirty days before it
     * and from the moment it was carried out, in one query for all of them. Absent, never zero, when a side has no leads.
     *
     * @return array<int, array<string, mixed>>
     */
    private function impact($executed): array
    {
        if ($executed->isEmpty()) {
            return [];
        }

        $q = LeadFunnel::stages()['qualified'];
        $days = self::BEFORE_DAYS;

        $rows = Lead::query()->reorder()
            ->join('campaigns as c', fn ($j) => $j->on('c.id', '=', 'leads.campaign_ref_id')->on('c.tenant_id', '=', 'leads.tenant_id'))
            ->join('recommended_actions as ra', fn ($j) => $j->on('ra.signal_ref', '=', DB::raw('c.uuid::text'))->on('ra.tenant_id', '=', 'leads.tenant_id'))
            ->whereIn('ra.id', $executed->pluck('id'))
            ->selectRaw("ra.id as action,
                count(*) filter (where leads.created_at < ra.executed_at and leads.created_at >= ra.executed_at - interval '{$days} days') as before_leads,
                count(*) filter (where leads.created_at < ra.executed_at and leads.created_at >= ra.executed_at - interval '{$days} days' and {$q}) as before_qualified,
                count(*) filter (where leads.created_at >= ra.executed_at) as after_leads,
                count(*) filter (where leads.created_at >= ra.executed_at and {$q}) as after_qualified")
            ->groupBy('ra.id')->toBase()->get()->keyBy('action');

        $side = fn (int $leads, int $qualified) => ['leads' => $leads, 'qualified' => $qualified, 'rate' => $leads > 0 ? round($qualified / $leads * 100, 1) : null];

        return $executed->mapWithKeys(function ($a) use ($rows, $side) {
            $r = $rows->get($a->id);

            return [$a->id => [
                'since' => CarbonImmutable::parse($a->executed_at)->toIso8601String(),
                'before' => $side((int) ($r->before_leads ?? 0), (int) ($r->before_qualified ?? 0)),
                'after' => $side((int) ($r->after_leads ?? 0), (int) ($r->after_qualified ?? 0)),
            ]];
        })->all();
    }
}
