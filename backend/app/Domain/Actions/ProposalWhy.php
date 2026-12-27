<?php

namespace App\Domain\Actions;

use App\Enums\LeadStatus;
use App\Models\ActionProposal;
use App\Models\Lead;

/**
 * The "why" of one proposal as three plain things: the reason, the evidence and how sure it is.
 *
 * Everything is counted inside the system from this workspace's own rows. Nothing here is built from, or sent to,
 * a model, and no spend figure or customer field is in it: the evidence is whole counts of leads, nothing else.
 * The same answer is safe to hand to a model's prompt only after it passes the payload guard (counts and fixed words).
 */
final class ProposalWhy
{
    public const WINDOW_DAYS = 14;

    /** The counts of a campaign no lead is tied to. */
    public const NO_LEADS = ['tied' => 0, 'leads' => 0, 'qualified' => 0];

    /** @return list<string> the statuses that count as qualified, here and in the grouped read */
    private static function qualifiedStatuses(): array
    {
        return [LeadStatus::Qualified->value, LeadStatus::Appointment->value, LeadStatus::Negotiation->value, LeadStatus::Won->value];
    }

    /**
     * The same three counts for many campaigns in one query: every lead tied, those in the window, and those of them qualified.
     *
     * @param  list<int>  $campaignIds
     * @return array<int, array{tied:int,leads:int,qualified:int}> by campaign id; a campaign with no leads is absent
     */
    public static function countsFor(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $since = now()->subDays(self::WINDOW_DAYS);
        $statuses = self::qualifiedStatuses();
        $marks = implode(', ', array_fill(0, count($statuses), '?'));

        return Lead::query()->reorder()->whereIn('campaign_ref_id', $campaignIds)
            ->selectRaw("campaign_ref_id, count(*) as tied, count(*) filter (where leads.created_at >= ?) as recent, count(*) filter (where leads.created_at >= ? and leads.status in ({$marks})) as good", [$since, $since, ...$statuses])
            ->groupBy('campaign_ref_id')->toBase()->get()
            ->mapWithKeys(fn ($r) => [(int) $r->campaign_ref_id => ['tied' => (int) $r->tied, 'leads' => (int) $r->recent, 'qualified' => (int) $r->good]])->all();
    }

    /**
     * @param  array{tied:int,leads:int,qualified:int}|null  $counts  the campaign's counts when already read; null reads them here
     * @return array{reason: string, evidence: array<string, int|string>, sample: int, confidence: string, window_days: int, link: ?string, uses_ai: bool}
     */
    public static function for(ActionProposal $p, ?array $counts = null): array
    {
        $campaign = $p->campaign;
        $leads = $counts['leads'] ?? 0;
        $qualified = $counts['qualified'] ?? 0;

        if ($campaign !== null && $counts === null) {
            $base = Lead::query()->where('campaign_ref_id', $campaign->id)->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS));
            $leads = (clone $base)->count();
            $qualified = (clone $base)->whereIn('status', self::qualifiedStatuses())->count();
        }

        return [
            'reason' => (string) $p->reason,
            'evidence' => ['action' => $p->action, 'leads' => $leads, 'qualified' => $qualified],
            'sample' => $leads,
            'confidence' => self::confidence($leads),
            'window_days' => self::WINDOW_DAYS,
            'link' => $campaign !== null ? '/leads?campaign_ref='.$campaign->uuid : null,
            'uses_ai' => false,
        ];
    }

    /** More leads behind it, more sure: under 15 is low, from 50 high. A proposal with no campaign has no sample at all. */
    public static function confidence(int $sample): string
    {
        return $sample >= 50 ? 'high' : ($sample >= 15 ? 'medium' : 'low');
    }
}
