<?php

namespace App\Domain\Agents;

/**
 * Which routine runs may be explained by a language model, and what each may hand it.
 *
 * Only routines whose facts are counts of customers qualify: nothing here names a customer, a phone or a message. The
 * routines that read ad spend, budgets or revenue are held until the owner decides whether those figures may leave the
 * product: they are refused here, before anything is built to send, so a code path added later cannot open them by
 * accident. Opening one is a change to {@see self::EXPLAINABLE} in a reviewed pull request, never a setting a workspace
 * flips, and it still goes through the platform's quota and the workspace's own key.
 */
final class RoutineModelPolicy
{
    /** routine => what its model facts are made of. Counts of customers, nothing else. */
    public const EXPLAINABLE = [
        'hot_lead_review' => 'customer counts',
        'stale_lead_review' => 'customer counts',
        'lead_quality_review' => 'campaign counts',
    ];

    /** Held for the owner's decision: their facts would carry spend, budget or revenue. */
    public const HELD_FOR_OWNER = ['daily_analysis', 'budget_guard', 'creative_review', 'weekly_report'];

    public static function mayExplain(string $routine): bool
    {
        return array_key_exists($routine, self::EXPLAINABLE);
    }

    /** @return 'allowed'|'owner_decision_pending'|'not_explained' */
    public static function stateOf(string $routine): string
    {
        return match (true) {
            self::mayExplain($routine) => 'allowed',
            in_array($routine, self::HELD_FOR_OWNER, true) => 'owner_decision_pending',
            default => 'not_explained',
        };
    }
}
