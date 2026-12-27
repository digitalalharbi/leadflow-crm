<?php

namespace App\Domain\Agents;

/**
 * Which routine runs may be explained by a language model, and what each may hand it.
 *
 * Only routines whose facts are whole counts qualify: nothing here names a customer, a campaign, a phone or a message,
 * and nothing is an amount. The owner decided on 26 December 2026 that spend, budgets, revenue and customer data never
 * go to an outside model: the routines that read them ({@see self::INTERNAL_ONLY}) are analysed and explained by the
 * product's own rules and are refused here, before anything is built to send, so a code path added later cannot open
 * them by accident. Even for the allowed ones the facts pass {@see ModelPayloadGuard::assertCounts()}. Changing this list
 * is a reviewed pull request, never a setting a workspace flips.
 */
final class RoutineModelPolicy
{
    /** routine => what its model facts are made of. Counts of customers, nothing else. */
    public const EXPLAINABLE = [
        'hot_lead_review' => 'customer counts',
        'stale_lead_review' => 'customer counts',
        'lead_quality_review' => 'campaign counts',
    ];

    /** Decided by the owner: their facts carry spend, budget or revenue, so they run inside the product only. */
    public const INTERNAL_ONLY = ['daily_analysis', 'budget_guard', 'creative_review', 'weekly_report'];

    public static function mayExplain(string $routine): bool
    {
        return array_key_exists($routine, self::EXPLAINABLE);
    }

    /** @return 'allowed'|'internal_only'|'not_explained' */
    public static function stateOf(string $routine): string
    {
        return match (true) {
            self::mayExplain($routine) => 'allowed',
            in_array($routine, self::INTERNAL_ONLY, true) => 'internal_only',
            default => 'not_explained',
        };
    }
}
