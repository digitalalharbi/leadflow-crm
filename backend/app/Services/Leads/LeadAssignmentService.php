<?php

namespace App\Services\Leads;

use App\Domain\Leads\LoadRules;
use App\Domain\Leads\WorkloadBalancer;
use App\Domain\Notifications\ImportantAlerts;
use App\Domain\Sla\BusinessHours;
use App\Enums\ActivityType;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Notifications\LeadAssignedNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeadAssignmentService
{
    public function __construct(
        private ActivityLogger $activities,
        private WorkloadBalancer $workload,
    ) {}

    /**
     * The tenant's default policy for a lead arriving with nobody named on it.
     * Honours `assignment_mode`, so a workspace that wants to triage by hand
     * keeps doing that.
     */
    public function pickAssignee(Tenant $tenant, ?Lead $lead = null): ?User
    {
        $settings = $tenant->settings;

        $this->unassignedReason = null;

        if (! $settings || $settings->assignment_mode !== 'round_robin') {
            // Not a failure: this workspace triages by hand, and the queue says so.
            $this->unassignedReason = 'manual';

            return null;
        }

        return $this->byStrategy($tenant, $lead);
    }

    /**
     * The workspace's chosen strategy, used wherever a lead needs an owner and
     * no particular person was named.
     */
    public function byStrategy(Tenant $tenant, ?Lead $lead = null): ?User
    {
        /*
         * Narrowing, not a list of competing strategies.
         *
         * Each step below answers "is there a smaller group that should have
         * this lead?" and gets out of the way when it has no opinion. A
         * workspace that has set none of them lands exactly where it did
         * before — whoever is least busy — which is the only honest default for
         * something that decides who talks to a customer.
         *
         * The order is deliberate. Knowing the project beats speaking the
         * language beats covering the city: a rep on the النرجس team should get
         * a النرجس lead even if somebody in Riyadh is nominally closer to it,
         * because what the customer asks about is the project — and sharing a
         * language beats sharing a city, because a rep who cannot be understood
         * is no nearer for being in the same place.
         */
        $this->unassignedReason = null;
        $everyone = $this->assignable($tenant, $lead);

        if ($everyone->isEmpty()) {
            $this->unassignedReason ??= 'nobody_available';

            return null;
        }

        /*
         * Every narrowing that actually changed the set is written down, so "why did this rep
         * get it?" has an answer that is not a guess: the rules that applied, the strategy that
         * chose among what was left, and how many were left.
         */
        $rules = [];
        $candidates = $everyone;

        foreach ([
            'project' => fn ($c) => $this->whoKnowsTheProject($c, $lead),
            'language' => fn ($c) => $this->whoSpeaksTheLanguage($c, $lead),
            'region' => fn ($c) => $this->whoSellsThere($c, $lead),
            'type' => fn ($c) => $this->whoTakesTheType($c, $lead),
        ] as $rule => $narrow) {
            $narrowed = $narrow($candidates);

            if ($narrowed !== null) {
                $candidates = $narrowed;
                $rules[] = $rule;
            }
        }

        $strategy = match ($tenant->settings?->assignment_strategy) {
            'round_robin' => 'round_robin',
            'performance' => 'performance',
            // Workload is the default: taking turns lets one rep's backlog grow
            // while another sits idle, and keeps feeding leads to someone away.
            default => 'workload',
        };

        $picked = match ($strategy) {
            'round_robin' => $this->rotateAmong($tenant, $candidates),
            'performance' => $this->workload->pickByPerformance($tenant, $candidates),
            default => $this->workload->pick($tenant, $candidates),
        };

        $this->lastWhy = $picked ? [
            'user_id' => $picked->id,
            'rules' => $rules,
            'strategy' => $strategy,
            'candidates' => $candidates->count(),
            // Someone was away: the choice was made among those who are in.
            'availability' => $everyone->count() < User::where('tenant_id', $tenant->id)->whereIn('role', [Role::Sales->value, Role::Manager->value])->where('is_active', true)->count(),
        ] : null;

        return $picked;
    }

    /** Why the most recent pick found nobody (null when it found someone, or was never asked). */
    private ?string $unassignedReason = null;

    /** The reasons behind the most recent pick, until `assign()` writes them onto the lead's story. */
    private ?array $lastWhy = null;

    /**
     * The reps who take this kind of deal. Null when the lead has not said, nobody has said what
     * they take, or nobody left takes it — the lead still needs an owner.
     *
     * @param  Collection<int,User>  $candidates
     * @return Collection<int,User>|null
     */
    private function whoTakesTheType(Collection $candidates, ?Lead $lead): ?Collection
    {
        if (blank($lead?->transaction_type)) {
            return null;
        }

        $takers = $candidates->filter(fn (User $user) => $user->handlesType($lead->transaction_type))->values();

        return $takers->isEmpty() || $takers->count() === $candidates->count() ? null : $takers;
    }

    /**
     * Everyone who can take THIS lead right now.
     *
     * Three hard limits, then one soft one, in this order:
     *
     *   1. Away or deactivated people are left out, falling back to the whole active team when all of them are
     *      away — a lead that belongs to nobody is worse than one waiting on a rep who is back on Sunday.
     *   2. A person who cannot see the lead's project is never a candidate. Distribution never goes beyond
     *      project membership, however idle they are. (No lead in hand: no project to check.)
     *   3. A person at their own ceiling of open leads is full, and is left out.
     *   4. Of what is left, those who are on shift now come first; when nobody is, everybody stays — a lead that
     *      arrives at night is owned by someone who will see it in the morning rather than by no one.
     *
     * An empty answer records WHY (`no_project_member`, `at_capacity`, `nobody_available`) so the unassigned
     * queue can say what to fix instead of only that it is full.
     *
     * @return Collection<int,User>
     */
    private function assignable(Tenant $tenant, ?Lead $lead = null): Collection
    {
        $base = fn () => User::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('role', [Role::Sales->value, Role::Manager->value])
            ->orderBy('id');

        $available = $base()->available()->get();
        $settings = LoadRules::settings($tenant);
        $pool = $available->isNotEmpty() ? LoadRules::observed($available, $settings) : $base()->where('is_active', true)->get();

        if ($pool->isEmpty()) {
            $this->unassignedReason = 'nobody_available';

            return $pool;
        }

        if ($lead !== null) {
            $members = $pool->filter(fn (User $user) => $user->reaches($lead->project_id))->values();

            if ($members->isEmpty()) {
                $this->unassignedReason = 'no_project_member';

                return $members;
            }

            $pool = $members;
        }

        $capped = $pool->filter(fn (User $user) => $user->max_open_leads !== null)->pluck('id')->all();

        if ($capped !== []) {
            $open = $this->workload->openCounts($tenant, $capped);
            $room = $pool->filter(fn (User $user) => $user->max_open_leads === null || ($open[$user->id] ?? 0) < $user->max_open_leads)->values();

            if ($room->isEmpty()) {
                $this->unassignedReason = 'at_capacity';

                return $room;
            }

            $pool = $room;
        }

        // A team at its own ceiling is full for everyone on it, whatever each person's own cap says.
        $underTeam = LoadRules::underTeamCeiling($tenant, $pool, $settings, $this->workload);

        if ($underTeam->isEmpty()) {
            $this->unassignedReason = 'at_capacity';

            return $underTeam;
        }

        $pool = $underTeam;
        $onShift = $pool->filter(fn (User $user) => BusinessHours::forPerson($user, $settings)->isOpenAt(now()))->values();

        return $onShift->isNotEmpty() ? $onShift : $pool;
    }

    /**
     * The project's own team, when the lead belongs to a project that has one.
     *
     * A developer selling three compounds does not have one sales team, it has
     * three: the rep who knows النرجس can answer what the service charge covers,
     * and the rep who does not has to go and ask.
     *
     * Null means no opinion — no project, no team, or nobody on it available —
     * and the lead falls through rather than being held.
     *
     * @param  Collection<int,User>  $candidates
     * @return Collection<int,User>|null
     */
    private function whoKnowsTheProject(Collection $candidates, ?Lead $lead): ?Collection
    {
        if (! $lead?->project_id) {
            return null;
        }

        $onProject = User::query()
            ->whereIn('id', $candidates->pluck('id'))
            ->whereHas('projects', fn ($q) => $q->where('projects.id', $lead->project_id))
            ->pluck('id')
            ->all();

        $team = $candidates->whereIn('id', $onProject)->values();

        return $team->isEmpty() ? null : $team;
    }

    /**
     * The reps who can talk to this lead.
     *
     * The language comes from the lead's own number — a +92 number is dialled
     * from Pakistan, and whoever on the team speaks Urdu will have a better
     * first call than whoever is least busy. Nothing on a lead form says this;
     * the country code is the only field that comes from somewhere real.
     *
     * Null when the number says nothing, when nobody has said what they speak,
     * or when nobody left speaks it — a lead whose language nobody on the team
     * has claimed still needs an owner, and a rep reaching for an interpreter
     * is better than a lead nobody calls.
     *
     * @param  Collection<int,User>  $candidates
     * @return Collection<int,User>|null
     */
    private function whoSpeaksTheLanguage(Collection $candidates, ?Lead $lead): ?Collection
    {
        $language = $lead?->language();

        if ($language === null) {
            return null;
        }

        $speakers = $candidates->filter(fn (User $user) => $user->speaksLanguage($language))->values();

        /*
         * Everybody "speaks" every language until somebody claims otherwise, so
         * a set that did not shrink is a set nobody has an opinion about —
         * return null and let the next step work on the original rather than a
         * copy of it.
         */
        return $speakers->isEmpty() || $speakers->count() === $candidates->count()
            ? null
            : $speakers;
    }

    /**
     * The reps who sell in the lead's city.
     *
     * Null when the lead has no city, or when nobody has said which cities they
     * cover, or when none of the remaining candidates covers it — a lead from a
     * city nobody claims still needs an owner, and giving it to somebody is
     * better than giving it to no one.
     *
     * @param  Collection<int,User>  $candidates
     * @return Collection<int,User>|null
     */
    private function whoSellsThere(Collection $candidates, ?Lead $lead): ?Collection
    {
        if (blank($lead?->city)) {
            return null;
        }

        $covering = $candidates->filter(fn (User $user) => $user->coversCity($lead->city))->values();

        /*
         * Everybody "covers" a city when nobody has set coverage, so this only
         * narrows anything once somebody has. Returning null in that case keeps
         * the next step working on the same set rather than a copy.
         */
        return $covering->isEmpty() || $covering->count() === $candidates->count()
            ? null
            : $covering;
    }

    /**
     * Takes turns, counting a rep with a weight of three as three places in the
     * rotation — so the weight means the same thing under either strategy.
     *
     * @param  Collection<int,User>  $candidates
     */
    private function rotateAmong(Tenant $tenant, Collection $candidates): ?User
    {
        $settings = $tenant->settings;

        if (! $settings || $candidates->isEmpty()) {
            return null;
        }

        $slots = $candidates->flatMap(
            fn (User $user) => array_fill(0, $user->assignmentWeight(), $user)
        )->values();

        // Advance the cursor atomically so two concurrent webhooks never pick the
        // same rep twice in a row.
        return DB::transaction(function () use ($slots, $settings) {
            $fresh = $settings->newQuery()->lockForUpdate()->find($settings->id);
            $index = $fresh->round_robin_cursor % $slots->count();
            $fresh->increment('round_robin_cursor');

            return $slots[$index];
        });
    }

    /**
     * Round robin regardless of the tenant's default mode.
     *
     * An automation rule that says "assign" is an instruction, not a
     * preference: letting `assignment_mode: manual` veto it would mean a rule
     * the tenant wrote themselves silently does nothing, which is the worst
     * failure an automation product has.
     */
    public function roundRobin(Tenant $tenant): ?User
    {
        $settings = $tenant->settings;

        if (! $settings) {
            return null;
        }

        /*
         * Whoever can take a lead right now, falling back to the whole team
         * when everybody is away — an unassigned lead belongs to nobody and
         * appears on nobody's queue, which is worse than one waiting for a rep
         * who is back on Sunday.
         */
        $base = fn () => User::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('role', [Role::Sales->value, Role::Manager->value])
            ->orderBy('id');

        $candidates = $base()->available()->get();

        if ($candidates->isEmpty()) {
            $candidates = $base()->where('is_active', true)->get();
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        // Advance the cursor atomically so two concurrent webhooks never pick the
        // same rep twice in a row.
        return DB::transaction(function () use ($candidates, $settings) {
            $fresh = $settings->newQuery()->lockForUpdate()->find($settings->id);
            $index = $fresh->round_robin_cursor % $candidates->count();
            $fresh->increment('round_robin_cursor');

            return $candidates[$index];
        });
    }

    /** Why the last pick left nobody: `manual`, `no_project_member`, `at_capacity` or `nobody_available`. */
    public function lastUnassignedReason(): ?string
    {
        return $this->unassignedReason;
    }

    /** Writes the reason a lead was left with nobody, quietly: it is a fact about the queue, not an edit to the lead. */
    public function noteUnassigned(Lead $lead, ?string $reason = null): void
    {
        $reason ??= $this->unassignedReason ?? 'nobody_available';
        Lead::withoutGlobalScopes()->whereKey($lead->id)->whereNull('assigned_to')->update(['unassigned_reason' => $reason]);
        $lead->setAttribute('unassigned_reason', $reason);
        $lead->syncOriginalAttribute('unassigned_reason');
    }

    /**
     * Distributes one lead by the workspace's strategy, safely under concurrency.
     *
     * The workspace's settings row is the mutex of its distribution: whoever holds it counts the loads, picks and
     * claims; the next caller waits and then counts again, so two workers can neither hand the same lead to two
     * people nor overfill a person's ceiling together. The lead row is locked and re-read inside the claim, so a
     * lead somebody else took a moment ago is left with them (null: it was not ours to give).
     */
    public function distribute(Tenant $tenant, Lead $lead, ?User $actor = null, bool $notify = true): ?User
    {
        return DB::transaction(function () use ($tenant, $lead, $actor, $notify) {
            TenantSetting::withoutGlobalScopes()->where('tenant_id', $tenant->id)->lockForUpdate()->first();

            $picked = $this->byStrategy($tenant, $lead);

            if ($picked === null) {
                $this->noteUnassigned($lead);

                return null;
            }

            return $this->claim($lead, $picked, $actor, $notify) ? $picked : null;
        });
    }

    /**
     * Gives an UNASSIGNED lead to a person, once. The row is locked and read again, so a lead that gained an owner
     * since the caller looked is never overwritten; false says "somebody got there first".
     */
    public function claim(Lead $lead, User $assignee, ?User $actor = null, bool $notify = true): bool
    {
        return DB::transaction(function () use ($lead, $assignee, $actor, $notify) {
            $fresh = Lead::withoutGlobalScopes()->whereKey($lead->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->assigned_to !== null) {
                $lead->refresh();

                return false;
            }

            $lead->refresh();
            $this->assign($lead, $assignee, $actor, $notify);

            return true;
        });
    }

    public function assign(Lead $lead, ?User $assignee, ?User $actor = null, bool $notify = true): Lead
    {
        $previous = $lead->assigned_to;
        $why = $this->lastWhy;
        $this->lastWhy = null;

        $lead->assigned_to = $assignee?->id;
        $lead->assigned_at = $assignee ? now() : null;

        // An owner ends the queue's reason for the lead being there.
        if ($assignee) {
            $lead->unassigned_reason = null;
        }

        $lead->save();

        if ($assignee) {
            ImportantAlerts::leadOwned($lead);
        }

        if ($assignee && $previous !== $assignee->id) {
            $this->activities->log(
                $lead,
                ActivityType::Assigned,
                $actor,
                null,
                ['assigned_to' => $assignee->id, 'assigned_to_name' => $assignee->name, 'from' => $previous]
                + ($why && $why['user_id'] === $assignee->id ? ['why' => $why] : []),
            );

            if ($notify) {
                $assignee->notify(new LeadAssignedNotification($lead));
            }
        }

        return $lead;
    }
}
