<?php

namespace App\Domain\Campaigns;

use App\Domain\Tracking\PlatformCapabilities;
use App\Models\RecommendedAction;
use App\Models\User;

/**
 * What to do about a campaign that buys leads nobody qualifies, who decides it, and what came of it.
 *
 * A campaign is flagged only on its own numbers against the workspace's own: at least `MIN_LEADS` leads and a qualified
 * share under half of everyone's. The advice is carried by the shared recommended-action contract (signal = the campaign,
 * action = pause_campaign, a sensitive one that only an admin or a manager approves and that never runs by itself).
 * Each row carries the scope the contract measures it on (source, campaign or ad), so the effect is the server's own count
 * of that scope's leads before and after, never a second calculation here.
 */
class CampaignAdvice
{
    public const MIN_LEADS = 10;

    /** The workspace-wide rule an approved pause is measured on (the contract counts one LeadCounters rule). */
    public const METRIC = 'wrong_fit';

    /**
     * @param  list<array<string, mixed>>  $campaigns  the campaign rows of the period (CampaignMetrics::rows)
     * @param  list<array<string, mixed>>  $sources  the source rows (SourceAttribution), each with its `family`
     * @param  list<array<string, mixed>>  $ads  the ad rows (CreativePerformance::rows)
     * @param  array{from:string,to:string}|null  $window  the period the rows were counted over, carried into each row's list link
     * @return list<array<string, mixed>>
     */
    public function for(array $campaigns, array $sources = [], array $ads = [], ?array $window = null): array
    {
        // Each level is judged against its own workspace-wide base, never against another level's.
        $levels = [
            'campaign' => ['rows' => $campaigns, 'ref' => fn ($r) => $r['id'], 'scope' => fn ($r) => $r['external_id'] ?? null, 'action' => 'pause_campaign', 'live' => fn ($r) => $r['status'] === 'active'],
            'source' => ['rows' => array_values(array_filter($sources, fn ($r) => ($r['family'] ?? 'unknown') !== 'unknown')), 'ref' => fn ($r) => $r['family'], 'scope' => fn ($r) => $r['family'], 'action' => 'review_source', 'live' => fn () => true],
            'ad' => ['rows' => $ads, 'ref' => fn ($r) => $r['id'], 'scope' => fn ($r) => $r['external_id'] ?? null, 'action' => 'review_source', 'live' => fn ($r) => $r['status'] === 'active'],
        ];

        // The latest live action per signal (a dismissed one is no longer a decision, so the advice returns).
        $refs = collect($levels)->flatMap(fn ($l) => array_map($l['ref'], $l['rows']))->unique()->values();
        $actions = RecommendedAction::query()
            ->where('signal_kind', 'recommendation')->whereIn('action', ['pause_campaign', 'review_source', 'shift_budget'])->where('status', '!=', RecommendedAction::DISMISSED)
            ->whereIn('signal_ref', $refs)->latest('id')->get()->unique(fn ($a) => $a->action.'|'.$a->signal_ref)->keyBy(fn ($a) => $a->action.'|'.$a->signal_ref);

        $names = User::query()->whereIn('id', $actions->flatMap(fn ($a) => [$a->proposed_by_user_id, $a->decided_by, $a->executed_by])->filter()->unique())->pluck('name', 'id');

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
                    // What the server measures the action on: the same lead column the shared contract counts (null: it cannot be measured).
                    'scope' => ($scopeRef = ($spec['scope'])($r)) === null ? null : ['kind' => $level, 'ref' => (string) $scopeRef],
                    // The list behind this row's lead count: the same leads, opened in the lead list.
                    'href' => $this->href($level, (string) $ref).($window ? '&date_from='.$window['from'].'&date_to='.$window['to'] : ''),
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
                ];
            }
        }

        return array_merge($out, $this->shift($campaigns, $actions, $names));
    }

    /**
     * Move budget from the weakest campaign to the strongest: one proposal, only when both spent in the same currency, the weakest
     * is a live noisy one (judged as above) and the strongest has qualified leads at a share above the workspace's own. It is a
     * proposal like any other: it spends money, so it is sensitive, waits for a manager inside the product and never runs by itself.
     *
     * @param  list<array<string, mixed>>  $campaigns
     * @return list<array<string, mixed>>
     */
    private function shift(array $campaigns, $actions, $names): array
    {
        $leads = array_sum(array_column($campaigns, 'leads'));
        $base = $leads > 0 ? array_sum(array_column($campaigns, 'qualified')) / $leads : null;
        $rate = fn ($r) => $r['leads'] > 0 ? $r['qualified'] / $r['leads'] : null;
        $paid = array_values(array_filter($campaigns, fn ($r) => $r['status'] === 'active' && ($r['spend'] ?? null) !== null && ($r['spend'] ?? 0) > 0 && $r['leads'] >= self::MIN_LEADS && filled($r['currency'] ?? null)));

        if ($base === null || count($paid) < 2) {
            return [];
        }

        usort($paid, fn ($a, $b) => $rate($a) <=> $rate($b));
        $weak = $paid[0];
        $strong = $paid[count($paid) - 1];

        if ($weak['id'] === $strong['id'] || $weak['currency'] !== $strong['currency'] || $rate($weak) >= $base / 2 || $rate($strong) <= $base || $strong['qualified'] < 1) {
            return [];
        }

        $a = $actions->get('shift_budget|'.$weak['id']);
        $done = $a && $a->status === RecommendedAction::EXECUTED;

        return [[
            'level' => 'budget',
            'subject' => ['id' => $weak['id'], 'name' => $weak['name'], 'platform' => $weak['platform'] ?? null],
            'to' => ['id' => $strong['id'], 'name' => $strong['name'], 'platform' => $strong['platform'] ?? null, 'rate' => round($rate($strong) * 100, 1)],
            'what' => ['leads' => $weak['leads'], 'qualified' => $weak['qualified'], 'rate' => round($rate($weak) * 100, 1), 'base' => round($base * 100, 1)],
            'why' => 'low_quality',
            'action' => 'shift_budget',
            'metric' => self::METRIC,
            'scope' => ($weak['external_id'] ?? null) === null ? null : ['kind' => 'campaign', 'ref' => (string) $weak['external_id']],
            'recommended' => $a ? [
                'id' => $a->uuid, 'status' => $a->status,
                'proposed_by' => $names[$a->proposed_by_user_id] ?? null, 'decided_by' => $names[$a->decided_by] ?? null, 'executed_by' => $names[$a->executed_by] ?? null,
                'baseline' => $a->baseline, 'after' => $a->after,
            ] : null,
            'state' => $done ? 'done' : ($a ? 'waiting' : 'advice'),
        ]];
    }

    private function href(string $level, string $ref): string
    {
        return match ($level) {
            'campaign' => '/leads?campaign_ref='.rawurlencode($ref),
            'ad' => '/leads?ad_ref='.rawurlencode($ref),
            default => '/leads?'.implode('&', array_map(fn ($p) => 'platform[]='.rawurlencode($p), PlatformCapabilities::valuesOf($ref) ?: [$ref])),
        };
    }
}
