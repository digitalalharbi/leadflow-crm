<?php

namespace App\Domain\Insights;

use Illuminate\Database\Eloquent\Builder;

/**
 * The conditions behind the discovery rules that the leads list has no other word for. The detector counts
 * with these and the list applies the very same ones when the finding's link opens it, so the number on a
 * finding is the length of the list it opens, by construction.
 */
class FindingLists
{
    /** Leads that arrived live: not imported history, not a test. */
    public static function fresh(Builder $q): Builder
    {
        return $q->whereNull('leads.history_imported_at')->where('leads.is_test', false);
    }

    /** Nobody has touched the lead since before this day (its last contact, else the day it entered its stage, else its arrival). */
    public static function idleBefore(Builder $q, string $date): Builder
    {
        return $q->whereRaw('coalesce(leads.last_contact_at, leads.stage_entered_at, leads.created_at) < ?', [$date.' 00:00:00']);
    }

    /** A person tried to reach the lead in these days and wrote down no outcome. */
    public static function outcomeBlank(Builder $q, string $from, string $to): Builder
    {
        return $q->whereExists(fn ($e) => $e->selectRaw('1')->from('lead_activities')->whereColumn('lead_activities.lead_id', 'leads.id')
            ->whereNotNull('lead_activities.user_id')->whereIn('lead_activities.type', ['called', 'no_answer', 'contacted'])
            ->whereNull('lead_activities.attempt_outcome')->whereBetween('lead_activities.created_at', [$from.' 00:00:00', $to.' 23:59:59']));
    }
}
