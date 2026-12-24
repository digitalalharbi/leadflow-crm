<?php

namespace App\Domain\Tracking;

/**
 * A campaign's links side by side: what each drew and what it became, and which one is ahead.
 *
 * Built from rows the list already holds (no further query). A link with no campaign goes under "no campaign" — never
 * dropped. "Ahead" is by accepted leads, then clicks; with fewer than 20 clicks on a link there is nothing to compare
 * and none is named, so a lucky handful is not announced as a winner.
 */
class CampaignLinkBoard
{
    private const MIN_CLICKS = 20;

    /**
     * @param  list<array<string,mixed>>  $rows  resolved link resources, each with `stats`
     * @return list<array<string,mixed>>
     */
    public function build(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $campaign = $row['campaign'] ?? null;
            $key = $campaign['id'] ?? 'none';
            $groups[$key] ??= ['campaign' => $campaign, 'links' => []];
            $groups[$key]['links'][] = $row;
        }

        $out = [];

        foreach ($groups as $group) {
            $links = $group['links'];
            $sum = fn (string $k) => array_sum(array_map(fn ($l) => (int) ($l['stats'][$k] ?? 0), $links));
            $clicks = $sum('clicks');
            $eligible = array_filter($links, fn ($l) => (int) ($l['stats']['clicks'] ?? 0) >= self::MIN_CLICKS);
            usort($eligible, fn ($a, $b) => [$b['stats']['leads'], $b['stats']['clicks']] <=> [$a['stats']['leads'], $a['stats']['clicks']]);

            $out[] = [
                'campaign' => $group['campaign'],
                'links' => count($links),
                'live' => count(array_filter($links, fn ($l) => $l['is_live'] ?? false)),
                'clicks' => $clicks,
                'leads' => $sum('leads'),
                'conversion' => $clicks > 0 ? round($sum('leads') / $clicks * 100, 1) : null,
                'ahead' => count($eligible) >= 2 ? $eligible[0]['id'] : null,
                'link_ids' => array_column($links, 'id'),
            ];
        }

        usort($out, fn ($a, $b) => $b['clicks'] <=> $a['clicks']);

        return $out;
    }
}
