<?php

namespace App\Domain\Leads;

use Illuminate\Database\Eloquent\Builder;

/**
 * The lists a rep works from, each defined once.
 *
 * A count beside a chip and the rows behind it must be the same predicate, or
 * pressing a chip lands on a different number. The predicates live in
 * {@see LeadCounters}; a view is a name for one of them, so the segment counts,
 * the dashboard cards and the list filter all read the same SQL.
 */
class LeadViews
{
    /** Every named list, in the order the segments are shown. */
    public const KEYS = [
        'needs_human', 'no_reply', 'high_value', 'new_today', 'qualified', 'stalled', 'interested',
        'hot', 'awaiting_contact', 'overdue', 'needs_follow_up', 'priority', 'unassigned', 'replied', 'uncontacted', 'wrong_fit', 'attention', 'attention_all', 'reply_waiting', 'due_later_today',
        'hot_unassigned', 'no_reply_48h', 'due_today', 'mine_today', 'team_waiting', 'automated', 'queue', 'rep_called', 'rep_whatsapped', 'rep_no_action',
        'not_qualified', 'needs_review', 'unassessed', 'unreachable', 'ready', 'message_failed', 'interest_late',
    ];

    /**
     * @param  string  $timezone  The workspace's, because "today" is a local day.
     * @return array<string,string>
     */
    public static function sql(string $timezone = 'UTC', int $targetMinutes = LeadCounters::DEFAULT_TARGET_MINUTES, int $userId = 0): array
    {
        return array_intersect_key(LeadCounters::sql($timezone, $targetMinutes, $userId), array_flip(self::KEYS));
    }

    public static function apply(Builder $query, ?string $key, string $timezone = 'UTC', int $targetMinutes = LeadCounters::DEFAULT_TARGET_MINUTES, int $userId = 0): void
    {
        if ($key !== null && in_array($key, self::KEYS, true)) {
            LeadCounters::apply($query, $key, $timezone, $targetMinutes, $userId);
        }
    }
}
