<?php

namespace App\Domain\Campaigns;

/**
 * What to consider doing about each ad, with the reason, the evidence and how sure the numbers are.
 *
 * Computed inside the system from the ad rows the screen already shows (`CreativePerformance::rows`): no spend figure and
 * no customer data leaves it. It only advises. Nothing here changes an ad: an action is a proposal a manager decides
 * (the shared recommended-action contract), and a row with no external id has none.
 *
 * Every row is {reason, action, confidence, evidence[], href}. A rule stays silent when its numbers are absent
 * (an ad nobody measured is not "bad"), and an ad judged on fewer than `MIN_LEADS` leads is never judged on its quality.
 * Confidence follows the sample the rule stands on, not how dramatic the number is: under 10 leads is `low`,
 * 10 to 29 `medium`, 30 or more `high`.
 */
final class AdRecommendations
{
    public const MIN_LEADS = 10;

    public const FATIGUE_AT = 50;

    /**
     * @param  list<array<string, mixed>>  $ads  CreativePerformance::rows
     * @return list<array{ad:array{id:string,name:string,platform:?string},reason:string,action:string,confidence:string,evidence:list<array{key:string,value:float|int|string}>,href:string}>
     */
    public function for(array $ads, ?array $window = null, bool $withSpend = true): array
    {
        $leads = array_sum(array_column($ads, 'leads'));
        $base = $leads > 0 ? array_sum(array_column($ads, 'qualified')) / $leads : null;
        $out = [];

        foreach ($ads as $ad) {
            if (($ad['status'] ?? null) !== 'active') {
                continue;
            }

            $n = (int) $ad['leads'];
            $rate = $n > 0 ? (int) $ad['qualified'] / $n : null;
            // Evidence rows are {key, value}, so the by-key-name scrubber cannot see a cost in them: a person who may not see
            // what ads cost never gets it here (the rule still fires, it just does not quote the figure).
            $evidence = fn (array $extra = []) => array_values(array_filter([
                ['key' => 'leads', 'value' => $n],
                ['key' => 'qualified', 'value' => (int) $ad['qualified']],
                $rate === null ? null : ['key' => 'rate', 'value' => round($rate * 100, 1)],
                $base === null ? null : ['key' => 'base', 'value' => round($base * 100, 1)],
                ...array_filter($extra, fn ($e) => $withSpend || $e['key'] !== 'spend'),
            ]));
            $push = function (string $reason, string $action, array $extra = []) use (&$out, $ad, $n, $evidence, $window): void {
                $out[] = [
                    'ad' => ['id' => $ad['id'], 'name' => $ad['name'], 'platform' => $ad['platform'] ?? null],
                    'reason' => $reason,
                    'action' => $action,
                    'confidence' => $this->confidence($n),
                    'evidence' => $evidence($extra),
                    'href' => '/leads?ad_ref='.rawurlencode($ad['id']).($window ? '&date_from='.$window['from'].'&date_to='.$window['to'] : ''),
                ];
            };

            $spend = $ad['spend'] ?? null;

            if ($spend !== null && $spend > 0 && $n >= self::MIN_LEADS && (int) $ad['qualified'] === 0) {
                $push('spend_without_qualified', 'review_ad', [['key' => 'spend', 'value' => $spend]]);
            } elseif ($base !== null && $rate !== null && $n >= self::MIN_LEADS && $rate < $base / 2) {
                $push('low_quality', 'review_ad');
            } elseif ($base !== null && $rate !== null && $n >= self::MIN_LEADS && (int) $ad['qualified'] >= 3 && $rate >= $base * 1.5) {
                $push('strong_quality', 'keep_ad');
            }

            if (($ad['fatigue'] ?? null) !== null && $ad['fatigue'] >= self::FATIGUE_AT) {
                // Fatigue is the platform's own delivery curve: its sample is impressions, not leads.
                $out[] = [
                    'ad' => ['id' => $ad['id'], 'name' => $ad['name'], 'platform' => $ad['platform'] ?? null],
                    'reason' => 'fatigue',
                    'action' => 'refresh_creative',
                    'confidence' => ($ad['impressions'] ?? 0) >= 10000 ? 'high' : (isset($ad['impressions']) ? 'medium' : 'low'),
                    // Impressions the platform never reported are left out, not written as 0.
                    'evidence' => array_values(array_filter([['key' => 'fatigue', 'value' => $ad['fatigue']], isset($ad['impressions']) ? ['key' => 'impressions', 'value' => (int) $ad['impressions']] : null])),
                    'href' => '/creatives',
                ];
            }
        }

        return $out;
    }

    private function confidence(int $leads): string
    {
        return $leads >= 30 ? 'high' : ($leads >= self::MIN_LEADS ? 'medium' : 'low');
    }
}
