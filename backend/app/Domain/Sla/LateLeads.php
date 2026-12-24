<?php

namespace App\Domain\Sla;

use App\Domain\Leads\LeadCounters;
use App\Models\Lead;
use App\Models\TenantSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * "Late" for the first contact, defined ONCE.
 *
 * A lead is late when its OWN deadline has passed ({@see FirstContactDeadline}: the strictest of the workspace,
 * project, source and priority targets, counted in the workspace's working minutes by {@see BusinessHours}) and
 * nobody has made first contact. «يومي» (the `sla_breached` chip and each row's clock), the team board and the leads
 * list a team number opens all read this class, so the same scope gives the same count on every one of them.
 *
 * Rules only, read under the models' tenant scope: another workspace's lead is never reachable from here.
 */
final class LateLeads
{
    /** Leads looked at per call. More than any one person or team works at once; a bigger backlog is a distribution problem. */
    public const CAP = 5000;

    /**
     * The ids of the leads in `$scope` whose first-contact deadline has passed, mapped to the person who owns each.
     *
     * @param  Builder<Lead>  $scope  already narrowed (owner, project, priority); only never-contacted new leads are read from it
     * @return array<int,?int> lead id => assigned_to
     */
    public static function breached(Builder $scope, ?TenantSetting $settings, ?Carbon $now = null): array
    {
        $now ??= now();
        $found = [];

        (clone $scope)->reorder()
            ->whereRaw(LeadCounters::rule('uncontacted'))
            ->where('leads.status', 'new')
            ->with('project:id,automation_settings,scoring')
            ->orderBy('leads.id')
            ->limit(self::CAP)
            ->get(['leads.id', 'leads.tenant_id', 'leads.project_id', 'leads.assigned_to', 'leads.created_at', 'leads.first_contact_at', 'leads.history_imported_at', 'leads.platform', 'leads.is_priority'])
            ->each(function (Lead $lead) use ($settings, $now, &$found) {
                if ((FirstContactDeadline::for($lead, $settings, $now)['state'] ?? null) === 'breached') {
                    $found[(int) $lead->id] = $lead->assigned_to !== null ? (int) $lead->assigned_to : null;
                }
            });

        return $found;
    }

    /** The ids as a SQL list that is safe to inline (integers only); `false` when there are none, never "everything". */
    public static function sqlIn(array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids === [] ? 'false' : 'leads.id in ('.implode(',', $ids).')';
    }

    /** Late = a promised follow-up that passed, or a first contact past its own deadline: the leads a person owes a call to. */
    public static function applyLate(Builder $query, ?TenantSetting $settings, string $timezone, int $target): Builder
    {
        $ids = array_keys(self::breached(Lead::query(), $settings));

        return $query->whereRaw('('.LeadCounters::rule('overdue', $timezone, $target).' or ('.LeadCounters::rule('open').' and '.self::sqlIn($ids).'))');
    }
}
