<?php

namespace App\Services\Work;

use App\Models\Task;
use App\Models\User;
use App\Support\CompanyContext;
use App\Support\ProjectContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which tasks a person may see. One definition, used by the tasks API and by the work board, so the two can never
 * disagree about what is "theirs". The tenant scope comes from the model; this adds the person, company and project limits.
 */
class TaskVisibility
{
    public function __construct(private ProjectContext $projects) {}

    public function for(User $user): Builder
    {
        $query = Task::query();

        if (! $user->seesAllLeads()) {
            $query->where(fn ($q) => $q->where('assigned_to', $user->id)->orWhere('created_by', $user->id));
        }

        // Limited to some companies: a task about another company's lead is not there.
        if (($companies = app(CompanyContext::class)->ids()) !== null) {
            $query->where(fn ($q) => $q->whereNull('lead_id')->orWhereIn('lead_id', fn ($l) => $l->select('id')->from('leads')->whereIn('company_id', $companies ?: [-1])));
        }

        // Limited to some projects: a task about a lead or project outside them is not there.
        if (($ids = $this->projects->ids()) !== null) {
            $ids = $ids ?: [-1];
            $query->where(function ($q) use ($ids, $user) {
                $q->whereIn('project_id', $ids)
                    ->orWhereIn('lead_id', fn ($l) => $l->select('id')->from('leads')->whereIn('project_id', $ids))
                    ->orWhere(fn ($own) => $own->whereNull('project_id')->whereNull('lead_id')->where('assigned_to', $user->id));
            });
        }

        return $query;
    }
}
