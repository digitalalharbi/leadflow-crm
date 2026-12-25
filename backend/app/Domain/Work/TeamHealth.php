<?php

namespace App\Domain\Work;

use App\Domain\Leads\LeadCounters;
use App\Enums\ActivityType;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\ActivityLogger;
use App\Services\Leads\LeadAssignmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a manager has to decide about the whole team, counted by the server over everything they may see: the pile of
 * late follow-ups nobody made (and who carries most of it), the leads owned by people who never signed in, and whether
 * the qualification rules are doing anything. Each number comes with the action that clears it; the actions here are
 * the approved, bulk side of it (the screen asks first).
 */
class TeamHealth
{
    /** Most rows one approved action touches, so a request never runs long; the answer says how many remain. */
    public const BATCH = 500;

    public function __construct(private LeadAssignmentService $assignment, private ActivityLogger $activities) {}

    /** @return array<string,mixed> */
    public function summary(User $viewer): array
    {
        $late = fn (): Builder => FollowUp::query()->visibleTo($viewer)->overdue();
        $automated = fn (): Builder => $late()->whereNull('created_by');

        $perRep = $late()->whereNotNull('assigned_to')->selectRaw('assigned_to, count(*) as late')->groupBy('assigned_to')->orderByDesc('late')->limit(5)->pluck('late', 'assigned_to');
        $names = User::query()->whereIn('id', $perRep->keys())->get(['id', 'uuid', 'name'])->keyBy('id');
        $oldest = $late()->min('due_at');

        $idle = $this->idleReps($viewer);

        $qualification = Lead::query()->visibleTo($viewer)->whereRaw(LeadCounters::rule('open'))
            ->selectRaw("count(*) filter (where coalesce(leads.qualification_status, 'unqualified') = 'unqualified') as unassessed, count(*) filter (where leads.qualification_status = 'qualified') as qualified, count(*) as open")
            ->first();

        return [
            'late_follow_ups' => [
                'total' => $late()->count(),
                'automated' => $automated()->count(),
                'oldest_days' => $oldest ? (int) Carbon::parse($oldest)->diffInDays(now()) : null,
                'worst_rep' => $perRep->isEmpty() ? null : ['id' => $names[$perRep->keys()->first()]->uuid ?? null, 'name' => $names[$perRep->keys()->first()]->name ?? null, 'late' => (int) $perRep->first()],
                'by_rep' => $perRep->map(fn ($n, $id) => ['id' => $names[$id]->uuid ?? null, 'name' => $names[$id]->name ?? null, 'late' => (int) $n])->filter(fn ($r) => $r['id'] !== null)->values()->all(),
            ],
            'idle_reps' => $idle + ['candidates' => $idle['rep_count'] === 0 ? [] : User::query()->where('tenant_id', $viewer->tenant_id)->where('is_active', true)->whereNotNull('last_login_at')->whereNotNull('tenant_id')->whereIn('role', ['sales', 'manager', 'sales_manager'])->orderByDesc('last_login_at')->limit(8)->get(['uuid', 'name'])->map(fn (User $u) => ['id' => $u->uuid, 'name' => $u->name])->all()],
            'qualification' => [
                'open' => (int) $qualification->open,
                'unassessed' => (int) $qualification->unassessed,
                'qualified' => (int) $qualification->qualified,
            ],
        ];
    }

    /**
     * People who own open leads and have never signed in: the leads sit with someone who cannot see them.
     *
     * @return array{reps:list<array<string,mixed>>,open_leads:int,rep_count:int}
     */
    public function idleReps(User $viewer): array
    {
        $rows = Lead::query()->reorder()->visibleTo($viewer)->whereRaw(LeadCounters::rule('open'))
            ->join('users', 'users.id', '=', 'leads.assigned_to')
            ->whereNull('users.last_login_at')->where('users.is_active', true)
            ->selectRaw('users.uuid as uuid, users.name as name, count(*) as open')
            ->groupBy('users.uuid', 'users.name')->orderByDesc('open')->get();

        return [
            'reps' => $rows->take(10)->map(fn ($r) => ['id' => $r->uuid, 'name' => $r->name, 'open' => (int) $r->open])->values()->all(),
            'open_leads' => (int) $rows->sum('open'),
            'rep_count' => $rows->count(),
        ];
    }

    /**
     * Closes the late follow-ups nobody made (no creator: a rule or the sequence engine) that are at least this old,
     * as cancelled with a note on the lead. Never touches a follow-up a person set.
     *
     * @return array{closed:int,remaining:int}
     */
    public function closeAutomated(User $actor, int $olderThanDays): array
    {
        $query = fn (): Builder => FollowUp::query()->visibleTo($actor)->overdue()->whereNull('created_by')->where('due_at', '<', now()->subDays($olderThanDays));
        $closed = 0;

        $query()->with('lead')->orderBy('id')->limit(self::BATCH)->get()->each(function (FollowUp $followUp) use ($actor, &$closed, $olderThanDays) {
            if (! $actor->can('update', $followUp)) {
                return;
            }

            DB::transaction(function () use ($followUp, $actor, $olderThanDays) {
                $followUp->update(['status' => FollowUp::CANCELLED]);
                $lead = $followUp->lead;
                $next = $lead->followUps()->pending()->orderBy('due_at')->value('due_at');
                $lead->forceFill(['next_follow_up_at' => $next])->saveQuietly();
                $this->activities->log($lead, ActivityType::NoteAdded, $actor, 'إغلاق جماعي لمتابعة آلية قديمة', ['bulk_close' => true, 'older_than_days' => $olderThanDays]);
            });
            $closed++;
        });

        return ['closed' => $closed, 'remaining' => $query()->count()];
    }

    /**
     * Hands the open leads of people who never signed in to one active colleague who did and can reach each lead's
     * project. A lead the colleague cannot reach is skipped and counted, never forced.
     *
     * @return array{moved:int,skipped:int,remaining:int}
     */
    public function reassignIdle(User $actor, User $to): array
    {
        $idleIds = fn (): Builder => Lead::query()->reorder()->visibleTo($actor)->whereRaw(LeadCounters::rule('open'))
            ->whereIn('leads.assigned_to', User::query()->whereNull('last_login_at')->where('is_active', true)->select('id'));
        $moved = 0;
        $skipped = 0;

        $idleIds()->orderBy('leads.id')->limit(self::BATCH)->get()->each(function (Lead $lead) use ($actor, $to, &$moved, &$skipped) {
            if (! $actor->can('assign', $lead) || ! $to->reaches($lead->project_id)) {
                $skipped++;

                return;
            }
            $this->assignment->assign($lead, $to, $actor, notify: false);
            $moved++;
        });

        return ['moved' => $moved, 'skipped' => $skipped, 'remaining' => max(0, $idleIds()->count() - $skipped)];
    }
}
