<?php

namespace App\Domain\Campaigns;

use App\Domain\Analytics\LeadFunnel;

/**
 * What an ad or a campaign earned, from the deal values people recorded on won leads, and nothing else.
 *
 *   revenue  the sum of the recorded deal values of the won leads. Absent (null) when the leads that were won carry no
 *            value (we cannot say what they earned), or when there is nothing to measure at all: no lead and no spend.
 *            A measured zero (leads came, none was won) is 0.
 *   profit   revenue minus the ad spend that bought it. It is not a margin: product and fulfilment costs are not
 *            recorded here. Absent whenever either side is absent.
 *   roas     revenue divided by spend, absent without spend or without revenue.
 *
 * The revenue is one rule (`LeadFunnel::wonRevenueSelect`), so the number equals the sum of the deal values of the list
 * a person opens with the same filters (the won leads of that ad or campaign in the same window).
 */
final class DealRevenue
{
    /** The aggregate columns every grouped query adds: won, won with a recorded value, and the revenue in minor units. */
    public static function select(): string
    {
        $won = LeadFunnel::stages()['won'];

        return "count(*) filter (where {$won} and leads.deal_value_minor is not null) as won_priced, ".LeadFunnel::wonRevenueSelect();
    }

    /**
     * @return array{revenue:?float, profit:?float, roas:?float, won_priced:int, won_unpriced:int}
     */
    public static function figures(int $leads, int $won, int $wonPriced, int $revenueMinor, ?int $spendMinor): array
    {
        $unpriced = max(0, $won - $wonPriced);
        $measured = $leads > 0 || ($spendMinor !== null && $spendMinor > 0);
        $revenue = $measured && ! ($won > 0 && $wonPriced === 0) ? $revenueMinor : null;
        $spendKnown = $spendMinor !== null;

        return [
            'revenue' => $revenue === null ? null : round($revenue / 100, 2),
            'profit' => $revenue !== null && $spendKnown ? round(($revenue - $spendMinor) / 100, 2) : null,
            'roas' => $revenue !== null && $spendKnown && $spendMinor > 0 ? round($revenue / $spendMinor, 2) : null,
            'won_priced' => $wonPriced,
            'won_unpriced' => $unpriced,
        ];
    }
}
