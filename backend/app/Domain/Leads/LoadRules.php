<?php

namespace App\Domain\Leads;

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The three optional distribution rules a workspace may switch on. Each one is off by default and changes nothing
 * until the workspace sets it: observed presence, the weight of an urgent lead, and a ceiling per team.
 */
final class LoadRules
{
    /** The workspace's settings, found by tenant id so a queued job or a sweep (no tenant context) still reads them. */
    public static function settings(Tenant $tenant): ?TenantSetting
    {
        return $tenant->settings ?? TenantSetting::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();
    }

    /**
     * Prefer the people who were seen working within the idle window. When nobody was, everybody stays: a lead that
     * belongs to nobody is worse than one waiting on a rep whose session is quiet.
     *
     * @param  Collection<int,User>  $available
     * @return Collection<int,User>
     */
    public static function observed(Collection $available, ?TenantSetting $settings): Collection
    {
        $idle = (int) ($settings?->presence_idle_minutes ?? 0);

        if ($idle <= 0) {
            return $available;
        }

        $seen = $available->filter(fn (User $user) => $user->last_seen_at !== null && $user->last_seen_at->gte(now()->subMinutes($idle)))->values();

        return $seen->isNotEmpty() ? $seen : $available;
    }

    /** What a hot or priority open lead counts as, in load and against a ceiling. 1 means a lead is a lead. */
    public static function urgentWeight(?TenantSetting $settings): int
    {
        return max(1, min(10, (int) ($settings?->urgent_load_weight ?? 1)));
    }

    /**
     * Leave out people whose team is at its ceiling. Null ceilings (none set) leave the pool as it was.
     *
     * @param  Collection<int,User>  $pool
     * @return Collection<int,User>
     */
    public static function underTeamCeiling(Tenant $tenant, Collection $pool, ?TenantSetting $settings, WorkloadBalancer $balancer): Collection
    {
        $ceilings = collect($settings?->team_capacity ?? [])->filter(fn ($cap, $team) => is_string($team) && (int) $cap > 0);

        if ($ceilings->isEmpty() || $pool->isEmpty()) {
            return $pool;
        }

        $members = User::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('team', $ceilings->keys()->all())
            ->get(['id', 'team']);

        $open = $balancer->openCounts($tenant, $members->pluck('id')->all());
        $load = $members->groupBy('team')->map(fn (Collection $team) => $team->sum(fn (User $m) => $open[$m->id] ?? 0));

        $full = $ceilings->filter(fn ($cap, $team) => ($load[$team] ?? 0) >= (int) $cap)->keys()->all();

        return $pool->reject(fn (User $user) => $user->team !== null && in_array($user->team, $full, true))->values();
    }
}
