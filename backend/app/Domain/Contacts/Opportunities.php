<?php

namespace App\Domain\Contacts;

use App\Domain\Leads\PipelineOverview;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one rule for "is this arrival somebody we already have an opportunity for".
 *
 * The same number in the SAME project is the same opportunity: re-engage it. The same number in ANOTHER project is the same
 * person with a second opportunity: it gets a row of its own, so what that project's enquiry was about is not lost into the
 * first one. A lead with no project is not "another project": it is unplaced, so it matches (and is placed by the arrival).
 */
final class Opportunities
{
    /**
     * Restricts a lead query to the opportunities an arrival for `$projectId` would continue.
     * Open ones first, then the latest, so a person with several is matched to the live one.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    public static function continuing(Builder $query, ?int $projectId): Builder
    {
        return $query
            ->when($projectId !== null, fn (Builder $q) => $q->where(fn (Builder $p) => $p->where('leads.project_id', $projectId)->orWhereNull('leads.project_id')))
            ->orderByRaw('(not ('.PipelineOverview::openSql().')) asc')
            ->orderByRaw('(leads.project_id is null) asc')
            ->orderByDesc('leads.id');
    }
}
