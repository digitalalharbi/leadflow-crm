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

    /** @return array{reason: string, evidence: array<string, int|string>, sample: int, confidence: string, window_days: int, link: ?string, uses_ai: bool} */
    public static function for(ActionProposal $p): array
    {
        $campaign = $p->campaign;
        $leads = 0;
        $qualified = 0;

        if ($campaign !== null) {
            $base = Lead::query()->where('campaign_ref_id', $campaign->id)->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS));
            $leads = (clone $base)->count();
            $qualified = (clone $base)->whereIn('status', [LeadStatus::Qualified, LeadStatus::Appointment, LeadStatus::Negotiation, LeadStatus::Won])->count();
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
